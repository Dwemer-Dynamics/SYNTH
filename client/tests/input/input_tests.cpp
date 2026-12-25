#include "fallout/dialogue_input.hpp"
#include "ui/menu_framework_ui.hpp"
#include "fallout/press_gesture.hpp"
#include "integration/external_requests.hpp"
#include "integration/papyrus_requests.hpp"
#include "client/social_task_input.hpp"
#include "client/private_narrator.hpp"
#include "client/hypnosis_command.hpp"
#include "client/named_place_command.hpp"
#include "client/object_npcs.hpp"
#include "client/menu_bridge_codec.hpp"
#include <filesystem>
#include <fstream>
#include <iterator>
#include <thread>
#include <chrono>
#include <iostream>
#include <stdexcept>
#include <string>
using namespace synth::input;
static_assert(sizeof(SynthExternalRequestV1)==1032 && offsetof(SynthExternalRequestV1,epoch)==16 &&
              offsetof(SynthExternalRequestV1,text)==24 && sizeof(SynthExternalAPIV1)==24);
#define CHECK(x) do { if (!(x)) throw std::runtime_error{#x}; } while(false)
int main() try {
    // Direct native builders replace invented `/slash` chat command parsing.
    CHECK(synth::client::HypnosisCommand::make_apply_command("be cheerful").kind ==
          synth::client::HypnosisCommand::Kind::apply);
    CHECK(synth::client::HypnosisCommand::make_apply_command("   ").kind ==
          synth::client::HypnosisCommand::Kind::malformed);
    CHECK(!synth::client::NamedPlaceCommand::make_command("Red Rocket", "Old gas station").help);
    CHECK(synth::client::NamedPlaceCommand::make_command("", "Missing name").help);
    const auto obj_ok = synth::client::ObjectNpcs::menu_command("Skully", "Grinning skull", true, "maleboston");
    CHECK(obj_ok && !obj_ok->malformed);
    CHECK(!synth::client::ObjectNpcs::menu_command("", "Missing name", false, "").has_value());
    {
        std::ifstream stream{std::filesystem::path{__FILE__}.parent_path()/"social-task-commands.json"};
        CHECK(stream.good());
        const std::string bytes{std::istreambuf_iterator<char>{stream},std::istreambuf_iterator<char>{}};
        const auto cases=synth::json::parse(bytes);
        for (const auto& test:cases.as_array()) {
            const auto* performer=test.find("performer");
            const auto parsed=synth::client::parse_social_task_input(test.find("text")->as_string(),
                performer ? performer->as_string() : "");
            const auto& expected=*test.find("expected");
            if (expected.is_null()) { CHECK(!parsed);continue; }
            CHECK(parsed);
            CHECK(parsed->recipient_name==expected.find("recipient_name")->as_string());
            CHECK(parsed->topic==expected.find("topic")->as_string());
            CHECK(parsed->when==expected.find("when")->as_string());
            CHECK(parsed->location_name==expected.find("location_name")->as_string());
        }
        CHECK(!synth::client::parse_social_task_input(std::string(1201,'x')));
        CHECK(!synth::client::parse_social_task_input(std::string{"talk to J\0un about repairs",26}));
        CHECK(!synth::client::parse_social_task_input(std::string{"talk to \xFF about repairs"}));
    }
    {
        using synth::ui::VoiceAction;
        synth::ui::detail::VoiceImportBridge bridge;
        CHECK(bridge.ticket() == 0 && bridge.take() == VoiceAction::none);
        CHECK(!bridge.request(VoiceAction::import_all,0));
        bridge.set_available(true);
        const auto old_frame = bridge.ticket();
        CHECK(bridge.request(VoiceAction::import_all,old_frame));
        CHECK(bridge.request(VoiceAction::cancel,old_frame));
        CHECK(bridge.take() == VoiceAction::cancel && bridge.take() == VoiceAction::none);
        CHECK(bridge.request(VoiceAction::import_all,old_frame));
        bridge.set_available(false);
        CHECK(bridge.take() == VoiceAction::none);
        CHECK(!bridge.request(VoiceAction::import_all,old_frame));
        bridge.set_available(true); // Same game generation, different session.
        const auto new_frame = bridge.ticket();
        CHECK(new_frame != old_frame);
        CHECK(bridge.request(VoiceAction::cancel,new_frame));
        CHECK(!bridge.request(VoiceAction::import_all,old_frame));
        CHECK(bridge.take() == VoiceAction::cancel);
        bridge.set_available(true); // Ordinary publication does not reset the live revision.
        CHECK(bridge.ticket() == new_frame);
        CHECK(bridge.request(VoiceAction::import_all,new_frame));
        CHECK(bridge.take() == VoiceAction::import_all);
    }
    {
        // Voice and typed drafts revalidate the same copied identity, never a matching name.
        synth::integration::PromptTarget target{{}, 1, 1, "Fallout4.esm", "Fallout4.esm", "save", "Preston", false, {}};
        using synth::core::ActorSnapshot;
        CHECK(target.matches(ActorSnapshot{1, "Renamed Preston", {1, 2, 3}, "Fallout4.esm", "save"}));
        CHECK(!target.matches(ActorSnapshot{2, "Preston", {}, "Fallout4.esm", "save"}));
        CHECK(!target.matches(ActorSnapshot{1, "Preston", {}, "Other.esp", "save"}));
        CHECK(!target.matches(ActorSnapshot{1, "Preston", {}, "Fallout4.esm", "other-save"}));
        const ActorSnapshot original{1, "Preston", {}, "Fallout4.esm", "save"};
        target.base_form_id = 2;
        CHECK(!target.matches(original));
        target.base_form_id = 1;
        target.base_origin_plugin = "Other.esp";
        CHECK(!target.matches(original));
    }
    synth::integration::ExternalConversationOwner owner;
    const std::string piper="save|Fallout4.esm|0x00000001", nick="save|Fallout4.esm|0x00000002";
    CHECK(owner.allows_ask(piper,true));
    CHECK(!owner.allows_ask(piper,false)); // Unknown busy work is never assumed to be this actor's.
    owner.begin(piper); owner.claim(piper);
    CHECK(owner.allows_ask(piper,false)); CHECK(owner.allows_ask(piper,true));
    CHECK(!owner.allows_ask(nick,false)); CHECK(!owner.allows_ask(nick,true));
    owner.claim(nick);
    CHECK(!owner.allows_ask(piper,false)); CHECK(!owner.allows_ask(nick,false));
    owner.idle();
    CHECK(owner.allows_ask(piper,true)); CHECK(!owner.allows_ask(nick,true));
    owner.end(nick); CHECK(!owner.allows_ask(nick,true));
    owner.end(piper); CHECK(owner.allows_ask(nick,true));
    owner.claim(std::nullopt); owner.claim(nick); CHECK(!owner.allows_ask(nick,false));
    owner.begin(nick); owner.claim(nick); CHECK(owner.allows_ask(nick,false));
    CHECK(!owner.allows_ask("other-save|Fallout4.esm|0x00000002",true));
    owner.begin(std::string{}); owner.claim(nick);
    CHECK(!owner.allows_ask(nick,true)); CHECK(!owner.allows_ask(nick,false));
    owner.end(""); CHECK(owner.allows_ask(nick,true)); // Failed recording releases its unresolved owner only.
    owner.begin(piper); owner.end(""); CHECK(!owner.allows_ask(nick,true));

    synth::integration::ExternalRequests external;
    CHECK(synth::integration::submit_papyrus_request(external,SYNTH_EXTERNAL_ASK,0x1234,"question")==SYNTH_EXTERNAL_UNAVAILABLE);
    external.set_available(true);
    for (const auto kind : {SYNTH_EXTERNAL_SPEAK_EXACT,SYNTH_EXTERNAL_COMMENT,SYNTH_EXTERNAL_REACT,SYNTH_EXTERNAL_ASK,SYNTH_EXTERNAL_OPEN_PROMPT}) {
        const auto no_text=kind==SYNTH_EXTERNAL_COMMENT || kind==SYNTH_EXTERNAL_OPEN_PROMPT;
        const auto text=no_text ? std::string_view{} : std::string_view{"  exact  text  "};
        CHECK(synth::integration::submit_papyrus_request(external,kind,-1,text)==SYNTH_EXTERNAL_ACCEPTED);
        const auto copy=external.take();
        CHECK(copy && copy->actor_form_id==UINT32_MAX && copy->kind==kind);
        CHECK(std::string_view{copy->text}==(no_text ? "" : "exact  text"));
    }
    CHECK(synth::integration::submit_papyrus_request(external,SYNTH_EXTERNAL_ASK,0x14,"question")==SYNTH_EXTERNAL_INVALID);
    CHECK(synth::integration::submit_papyrus_request(external,SYNTH_EXTERNAL_ASK,0,"question")==SYNTH_EXTERNAL_INVALID);
    CHECK(synth::integration::submit_papyrus_request(external,SYNTH_EXTERNAL_ASK,1,std::string(1001,'x'))==SYNTH_EXTERNAL_INVALID);
    CHECK(synth::integration::submit_papyrus_request(external,SYNTH_EXTERNAL_ASK,1,std::string_view{"a\0b",3})==SYNTH_EXTERNAL_INVALID);
    CHECK(synth::integration::submit_papyrus_request(external,SYNTH_EXTERNAL_ASK,1,"\xC0")==SYNTH_EXTERNAL_INVALID);
    external.set_available(false);
    const auto api_now=synth::integration::ExternalRequests::Clock::time_point{};
    SynthExternalRequestV1 request{};
    request.size=sizeof(request); request.kind=SYNTH_EXTERNAL_ASK; request.actor_form_id=0x1234;
    std::memcpy(request.text,"  literal /diary  ",sizeof("  literal /diary  "));
    CHECK(external.get_epoch()==0);
    CHECK(external.submit(&request,api_now)==SYNTH_EXTERNAL_UNAVAILABLE);
    external.set_available(true);request.epoch=external.get_epoch();
    CHECK(request.epoch!=0);
    CHECK(external.submit(&request,api_now)==SYNTH_EXTERNAL_ACCEPTED);
    request.text[2]='X';const auto copied=external.take(api_now);
    CHECK(copied && std::string{copied->text}=="literal /diary" && copied->actor_form_id==0x1234);
    CHECK(!external.take(api_now));
    CHECK(external.submit(nullptr,api_now)==SYNTH_EXTERNAL_INVALID);
    auto invalid=request;invalid.size=0;CHECK(external.submit(&invalid,api_now)==SYNTH_EXTERNAL_INVALID);
    invalid=request;invalid.reserved=1;CHECK(external.submit(&invalid,api_now)==SYNTH_EXTERNAL_INVALID);
    for(auto actor:{0u,0x14u}) { invalid=request;invalid.actor_form_id=actor;CHECK(external.submit(&invalid,api_now)==SYNTH_EXTERNAL_INVALID); }
    for(auto kind:{0u,6u,UINT32_MAX}) { invalid=request;invalid.kind=kind;CHECK(external.submit(&invalid,api_now)==SYNTH_EXTERNAL_INVALID); }
    invalid=request;std::memset(invalid.text,'a',sizeof(invalid.text));CHECK(external.submit(&invalid,api_now)==SYNTH_EXTERNAL_INVALID);
    invalid.text[1000]=0;CHECK(external.submit(&invalid,api_now)==SYNTH_EXTERNAL_ACCEPTED);
    CHECK(std::strlen(external.take(api_now)->text)==1000);
    for(const char* text:{""," \t\r\n","\xC0","\xED\xA0\x80"}) {
        invalid=request;std::memcpy(invalid.text,text,std::strlen(text)+1);CHECK(external.submit(&invalid,api_now)==SYNTH_EXTERNAL_INVALID);
    }
    invalid=request;invalid.kind=SYNTH_EXTERNAL_COMMENT;
    CHECK(external.submit(&invalid,api_now)==SYNTH_EXTERNAL_INVALID);
    invalid.text[0]=0;CHECK(external.submit(&invalid,api_now)==SYNTH_EXTERNAL_ACCEPTED);
    CHECK(external.take(api_now)->kind==SYNTH_EXTERNAL_COMMENT);
    invalid.kind=SYNTH_EXTERNAL_OPEN_PROMPT;CHECK(external.submit(&invalid,api_now)==SYNTH_EXTERNAL_ACCEPTED);
    CHECK(external.take(api_now)->kind==SYNTH_EXTERNAL_OPEN_PROMPT);
    invalid.text[0]='x';CHECK(external.submit(&invalid,api_now)==SYNTH_EXTERNAL_INVALID);
    for(auto kind:{SYNTH_EXTERNAL_SPEAK_EXACT,SYNTH_EXTERNAL_REACT,SYNTH_EXTERNAL_ASK}) {
        request.kind=kind;std::memcpy(request.text,"Keep  this spacing.\n",sizeof("Keep  this spacing.\n"));
        CHECK(external.submit(&request,api_now)==SYNTH_EXTERNAL_ACCEPTED);
        CHECK(std::string{external.take(api_now)->text}=="Keep  this spacing.");
    }
    CHECK(external.submit(&request,api_now)==SYNTH_EXTERNAL_ACCEPTED);
    CHECK(!external.take(api_now+synth::integration::ExternalRequests::lifetime));
    for(std::size_t i=0;i<external.capacity;++i) CHECK(external.submit(&request,api_now)==SYNTH_EXTERNAL_ACCEPTED);
    CHECK(external.submit(&request,api_now)==SYNTH_EXTERNAL_BUSY);
    external.set_available(false);external.set_available(true);
    CHECK(external.submit(&request,api_now)==SYNTH_EXTERNAL_STALE);
    CHECK(!external.take(api_now));request.epoch=external.get_epoch();
    std::atomic_uint accepted{};
    std::vector<std::thread> producers;
    for(int i=0;i<4;++i) producers.emplace_back([&] {
        for(int j=0;j<100;++j) if(external.submit(&request,api_now)==SYNTH_EXTERNAL_ACCEPTED) ++accepted;
    });
    for(auto& producer:producers)producer.join();
    CHECK(accepted==external.capacity);
    std::size_t drained{};while(external.take(api_now))++drained;CHECK(drained==accepted);

    TypedTextBuffer text{{5, 3}};
    CHECK(text.append("a") == TextEditResult::accepted);
    CHECK(text.append("\xC3\xA9") == TextEditResult::accepted);
    CHECK(text.code_points() == 2);
    CHECK(text.append("bc") == TextEditResult::code_point_limit);
    CHECK(text.append("\xC0") == TextEditResult::malformed_utf8);
    text.erase_last_code_point(); CHECK(text.text() == "a"); CHECK(text.take() == "a");

    PushToTalkState ptt{{Hand::left, false}};
    CHECK(ptt.apply({SemanticAction::push_to_talk, ButtonTransition::pressed, InputDevice::vr_controller, Hand::right}) == PttEventResult::wrong_hand);
    CHECK(ptt.apply({SemanticAction::push_to_talk, ButtonTransition::pressed, InputDevice::keyboard, Hand::none}) == PttEventResult::fallback_disabled);
    CHECK(ptt.apply({SemanticAction::push_to_talk, ButtonTransition::pressed, InputDevice::vr_controller, Hand::left}) == PttEventResult::accepted && ptt.active());

    VoiceCaptureGate gate; CHECK(!gate.options().open_microphone); CHECK(!gate.should_capture(true));
    gate.set_push_to_talk(true); CHECK(gate.should_capture());
    gate.set_suspended(CaptureSuspension::menu, true); CHECK(!gate.should_capture());
    gate.set_suspended(CaptureSuspension::menu, false); CHECK(gate.should_capture());
    gate.hard_halt(); CHECK(gate.terminal() && !gate.should_capture());

    SttUploadState uploads{2, 10}; auto generation = synth::core::RuntimeGeneration::initial();
    CHECK(uploads.add("capture_1", generation, 6) == UploadResult::accepted);
    CHECK(uploads.add("https://bad", generation, 1) == UploadResult::invalid_reference);
    CHECK(uploads.add("capture_2", generation, 5) == UploadResult::byte_limit);
    CHECK(uploads.mark_uploading("capture_1"));
    auto report = uploads.hard_halt(); CHECK(report.cancelled == 1 && report.released_bytes == 6 && report.terminal);
    CHECK(uploads.add("late", generation, 1) == UploadResult::terminal);

    using namespace std::chrono_literals;
    PressGesture gesture;
    const auto start = PressGesture::Clock::time_point{};
    CHECK(gesture.update(true, start) == PressGestureEvent::none);
    CHECK(gesture.update(false, start + 50ms) == PressGestureEvent::none);
    CHECK(gesture.update(false, start + 351ms) == PressGestureEvent::tap);
    CHECK(gesture.update(true, start + 1s) == PressGestureEvent::none);
    CHECK(gesture.update(false, start + 1050ms) == PressGestureEvent::none);
    CHECK(gesture.update(true, start + 1100ms) == PressGestureEvent::none);
    CHECK(gesture.update(false, start + 1150ms) == PressGestureEvent::double_tap);
    CHECK(gesture.update(true, start + 2s) == PressGestureEvent::none);
    CHECK(gesture.update(true, start + 2600ms) == PressGestureEvent::hold);
    CHECK(gesture.update(false, start + 2700ms) == PressGestureEvent::none);
    gesture.reset();
    CHECK(gesture.update(false, start + 4s) == PressGestureEvent::none);
    // Chatbox Stop control. The render thread queues a stop against the receipt
    // that drew the button; the game thread takes it once. Composing state is a
    // cached flag so the pump never reads renderer-owned state to pause on it.
    {
        using synth::ui::detail::ChatboxBridge;
        ChatboxBridge bridge;
        CHECK(!bridge.is_open()); CHECK(!bridge.take_stop_request());

        CHECK(bridge.request_open());
        const auto draft = bridge.consume_open_request();
        CHECK(draft.has_value()); CHECK(bridge.is_open());
        // A receipt that is not the live draft's stops nothing.
        CHECK(!bridge.request_stop(draft->revision + 1)); CHECK(!bridge.has_stop_request());
        CHECK(bridge.request_stop(draft->revision)); CHECK(bridge.has_stop_request());
        // Stop is not a second Cancel: the window stays up and the draft lives.
        CHECK(bridge.is_open()); CHECK(bridge.has_draft());
        CHECK(bridge.take_stop_request()); CHECK(!bridge.take_stop_request());

        // Closing alone neither queues a stop nor retracts one already pressed.
        CHECK(bridge.request_stop(draft->revision));
        bridge.cancel(draft->revision);
        CHECK(!bridge.is_open()); CHECK(!bridge.has_draft());
        CHECK(bridge.take_stop_request());
        CHECK(bridge.request_open());
        const auto quiet = bridge.consume_open_request();
        CHECK(quiet.has_value());
        bridge.cancel(quiet->revision);
        CHECK(!bridge.take_stop_request()); CHECK(!bridge.is_open());
    }
    {
        using synth::ui::detail::ChatboxBridge;
        ChatboxBridge bridge;
        synth::core::CancellationSource session{generation};
        synth::integration::PromptTarget target{};
        target.session = session.token();
        target.display_name = "Piper";
        CHECK(bridge.request_open(target));
        const auto draft = bridge.consume_open_request();
        CHECK(draft.has_value()); CHECK(bridge.is_open());

        // A retired session stops nothing, and the cached flag converges on the
        // next `has_draft()` the render lifecycle runs.
        session.cancel();
        CHECK(!bridge.request_stop(draft->revision)); CHECK(!bridge.has_stop_request());
        CHECK(!bridge.has_draft()); CHECK(!bridge.is_open());

        // Session cleanup drops a stop queued while the session was alive, and
        // retires the receipt so the renderer cannot re-queue it afterwards.
        synth::core::CancellationSource live{generation};
        synth::integration::PromptTarget next{};
        next.session = live.token();
        bridge.discard();
        CHECK(bridge.request_open(next));
        const auto pending = bridge.consume_open_request();
        CHECK(pending.has_value()); CHECK(bridge.request_stop(pending->revision));
        bridge.discard();
        CHECK(!bridge.take_stop_request()); CHECK(!bridge.is_open());
        CHECK(!bridge.request_stop(pending->revision)); CHECK(!bridge.take_stop_request());
    }
    // Without the framework header the Stop control is inert, like the window.
    CHECK(!synth::ui::Chatbox::is_open());
    CHECK(!synth::ui::Chatbox::take_stop_request());

    {
        synth::ui::detail::ControlMenuBridge bridge;
        CHECK(bridge.request_open(7, "Preston", "STANDARD", "standard"));
        const auto draft = bridge.consume_open_request();
        CHECK(draft.has_value());
        CHECK(bridge.submit(synth::ui::ControlAction::chat_mode, "WHISPER", draft->revision) == synth::ui::detail::ControlSubmit::accepted);
        const auto control_request = bridge.take_request();
        CHECK(control_request && control_request->generation == 7 && control_request->value == "WHISPER");
        CHECK(bridge.status().mode == "STANDARD");
        CHECK(bridge.status().pending_mode == "WHISPER");
        bridge.publish_status("WHISPER", "standard", "confirmed");
        CHECK(bridge.status().mode == "WHISPER");
        CHECK(bridge.status().pending_mode.empty());
        // The audience row echoes its request until the game thread publishes what the server acknowledged.
        CHECK(bridge.submit(synth::ui::ControlAction::audience, "everyone", draft->revision) == synth::ui::detail::ControlSubmit::accepted);
        CHECK(bridge.take_request()->action == synth::ui::ControlAction::audience && bridge.status().pending_audience == "everyone");
        bridge.publish_status("STANDARD", "standard", "Everyone needs Standard or Shout chat mode", "normal");
        CHECK(bridge.status().audience == "normal" && bridge.status().pending_audience.empty());
        bridge.publish_status("STANDARD", "standard", "Server dashboard opened in your browser");
        CHECK(bridge.status().audience == "normal");
        bridge.invalidate();
        CHECK(bridge.status().audience.empty());
        CHECK(!bridge.is_open());
        CHECK(bridge.submit(synth::ui::ControlAction::wait_here, "Preston", draft->revision) == synth::ui::detail::ControlSubmit::stale);
        CHECK(!bridge.take_request());
    }
    // Auto-close preserves exactly one owned wait/release/follow/diary request; load invalidation does not.
    for (auto action : {synth::ui::ControlAction::wait_here, synth::ui::ControlAction::release_wait,
                        synth::ui::ControlAction::follow_player, synth::ui::ControlAction::diary_target}) {
        synth::ui::detail::ControlMenuBridge bridge;
        CHECK(bridge.request_open(9, "Raider", "STANDARD", "standard"));
        const auto draft = bridge.consume_open_request();
        CHECK(bridge.submit(action, "Raider", draft->revision) == synth::ui::detail::ControlSubmit::accepted);
        bridge.cancel(draft->revision);
        CHECK(!bridge.is_open());
        const auto wait_request = bridge.take_request();
        CHECK(wait_request && wait_request->generation == 9 && wait_request->action == action);
        CHECK(!bridge.take_request());
        CHECK(bridge.request_open(10, "Preston", "STANDARD", "standard"));
        const auto next = bridge.consume_open_request();
        CHECK(bridge.submit(action, "Preston", next->revision) == synth::ui::detail::ControlSubmit::accepted);
        bridge.invalidate();
        CHECK(!bridge.take_request());
    }
    // Normal chat retains its selected actor and manual admission policy through native menu pause.
    {
        synth::ui::detail::ChatboxBridge bridge;
        synth::core::CancellationSource chat_owner{generation};
        synth::integration::PromptTarget target{chat_owner.token(), 0x1A4D7, 0x19FD9,
            "Fallout4.esm", "Fallout4.esm", "test-playthrough", "Preston", true, {}};
        CHECK(bridge.request_open(target));
        auto draft = bridge.consume_open_request();
        CHECK(draft && draft->target && draft->target->display_name == "Preston");
        CHECK(bridge.submit("hello", draft->revision) == synth::ui::detail::ChatboxSubmit::accepted);
        auto message = bridge.take_submission();
        CHECK(message && message->target && message->target->form_id == 0x1A4D7);
        CHECK(message->target->manual_chat);
        CHECK(!bridge.take_submission());
        CHECK(bridge.request_open(target));
        draft = bridge.consume_open_request();
        chat_owner.cancel();
        CHECK(bridge.submit("stale", draft->revision) == synth::ui::detail::ChatboxSubmit::stale);
        CHECK(!bridge.take_submission());
    }
    // The typed-recipient picker retains copied identities, not a display-name lookup.
    {
        using synth::ui::detail::ChatboxBridge;
        using synth::ui::detail::ChatboxSubmit;
        synth::core::CancellationSource picker_owner{generation};
        const auto option=[&](std::uint32_t form) {
            return synth::integration::PromptTarget{picker_owner.token(),form,form+100,
                "Fallout4.esm","Fallout4.esm","test-playthrough","Settler",true,"STANDARD",4,true};
        };
        auto first=option(0xFF000101),second=option(0xFF000102);
        ChatboxBridge bridge;
        CHECK(bridge.request_open(first,{first,second}));
        auto opened=bridge.consume_open_request();
        CHECK(opened&&opened->target&&opened->target->form_id==first.form_id&&opened->targets.size()==2);
        CHECK(!bridge.choose_target(2,opened->revision));
        CHECK(!bridge.choose_target(1,opened->revision+1));
        // Editing a renderer copy cannot inject a recipient into the bridge list.
        opened->targets[1].form_id=0xDEADBEEF;
        const auto chosen=bridge.choose_target(1,opened->revision);
        CHECK(chosen&&chosen->revision!=opened->revision&&chosen->target->form_id==second.form_id);
        CHECK(bridge.submit("wrong receipt",opened->revision)==ChatboxSubmit::stale);
        CHECK(!bridge.request_stop(opened->revision));
        bridge.cancel(opened->revision);CHECK(bridge.has_draft());
        CHECK(bridge.submit("Hello there",chosen->revision)==ChatboxSubmit::accepted);
        const auto sent=bridge.take_submission();
        CHECK(sent&&sent->target&&sent->draft_revision==chosen->revision);
        CHECK(sent->target->form_id==second.form_id&&sent->target->base_form_id==second.base_form_id&&
            sent->target->origin_plugin==second.origin_plugin&&sent->target->base_origin_plugin==second.base_origin_plugin&&
            sent->target->playthrough_id==second.playthrough_id&&sent->target->session.generation()==generation);
        CHECK(sent->target->nearby_conversation&&sent->target->manual_chat&&sent->target->conversation_mode=="STANDARD"&&
            sent->target->conversation_model_slot==4);
        CHECK(!bridge.take_submission());
        CHECK(bridge.request_open(first,{first,second}));
        const auto active=bridge.consume_open_request();picker_owner.cancel();
        CHECK(!bridge.choose_target(1,active->revision));
        CHECK(bridge.submit("expired",active->revision)==ChatboxSubmit::stale);
    }
    {
        using synth::ui::detail::ChatboxBridge;
        synth::core::CancellationSource picker_owner{generation};
        const synth::integration::PromptTarget first{picker_owner.token(),0xFF000201,0x200,
            "Fallout4.esm","Fallout4.esm","test-playthrough","Jun",true,"STANDARD",1,true};
        std::vector<synth::integration::PromptTarget> choices;
        for(std::uint32_t index=0;index<16;++index) {auto target=first;target.form_id+=index;choices.push_back(target);}
        ChatboxBridge bounded;
        CHECK(bounded.request_open(first,choices));bounded.discard();
        auto extra=first;extra.form_id+=16;choices.push_back(extra);
        CHECK(!bounded.request_open(first,choices));
        CHECK(!bounded.request_open(first,{first,first}));
        CHECK(!bounded.request_open(std::nullopt,{first}));
        synth::core::CancellationSource foreign{synth::core::RuntimeGeneration::from_value(generation.value()+1)};
        for(int bad_choice_case=0;bad_choice_case<5;++bad_choice_case) {
            auto target=first;target.form_id+=1;
            if(bad_choice_case==0)target.session=foreign.token();
            if(bad_choice_case==1)target.playthrough_id="different-save";
            if(bad_choice_case==2)target.base_form_id=0;
            if(bad_choice_case==3)target.nearby_conversation=false;
            if(bad_choice_case==4)target.manual_chat=false;
            CHECK(!bounded.request_open(first,{target}));
        }
    }
    // Flat wheel Write Diary and Other sub-wheel codec/bridge routing and CompanionOrders gating.
    {
        using Codec = synth::client::MenuBridgeCodec;
        using Host = Codec::HostAction;
        using synth::core::ActorSnapshot;
        using synth::core::Game;
        using synth::core::RuntimeSnapshot;
        using synth::core::RuntimeVariant;
        using synth::core::SceneIdentity;
        using synth::core::UnitVector3;
        using synth::core::WorldPose;
        using synth::core::WorldState;
        const auto make_scene = [&](synth::core::RuntimeGeneration gen, bool alive = true,
                                    std::uint32_t cell = 0x100, std::string save = "save-a") {
            ActorSnapshot player{0x14, "Nate", {0, 0, 0}, "Fallout4.esm", save};
            ActorSnapshot npc{0x1A4D7, "Preston", {10, 0, 0}, "Fallout4.esm", save, alive};
            WorldState world{"Sanctuary", "SanctuaryExt", "Commonwealth", "Clear", false, 100,
                             SceneIdentity{cell, 0x3C, "Fallout4.esm", "Fallout4.esm"}};
            WorldPose pose{{0, 0, 0}, UnitVector3::from({0, 1, 0}), UnitVector3::from({0, 0, 1})};
            return RuntimeSnapshot{Game::fallout4, RuntimeVariant::flat, gen, 1, synth::core::SnapshotClock::now(),
                                   pose, std::nullopt, std::nullopt, std::nullopt, std::move(player), {npc}, 100, world};
        };
        const auto gen = synth::core::RuntimeGeneration::from_value(42);
        synth::core::CancellationSource wheel_owner{gen};
        const auto scene = make_scene(gen);
        const std::string token = "tok-wheel";
        const auto ready_msg = R"({"version":1,"page":"1-2-3-4","action":"ready","nonce":"n1"})";
        const auto make_cmd = [&](std::string_view action, std::uint64_t opening, std::uint64_t req,
                                  std::string_view tok = "tok-wheel", std::string_view extra = "") {
            return std::string{R"({"version":1,"page":"1-2-3-4","token":")"} + std::string{tok} +
                R"(","generation":"42","opening":")" + std::to_string(opening) +
                R"(","request":)" + std::to_string(req) + R"(,"action":")" + std::string{action} +
                "\"" + std::string{extra} + "}";
        };
        const std::array<Codec::Row, 1> rows{{{0x1A4D7, "Preston", "Companion", true}}};

        // Default: follow_player is false (CompanionOrders=false) -> npcFollow omitted & refused.
        {
            Codec codec;
            CHECK(codec.ready(ready_msg, "n1"));
            Codec::Permissions perms{};
            perms.chat = true; perms.dashboard = true;
            perms.write_diary = true; perms.update_npc = true; perms.wait_here = true;
            CHECK(!perms.follow_player);
            const auto opened = codec.open(scene, wheel_owner.token(), token, rows, perms, true);
            CHECK(!opened.empty());
            const auto parsed = synth::json::parse(opened);
            const auto& caps = parsed.find("capabilities")->as_array();
            const auto has_cap = [&](std::string_view cap) {
                return std::ranges::any_of(caps, [&](const auto& v) { return v.is_string() && v.as_string() == cap; });
            };
            CHECK(has_cap("npcDiary") && has_cap("npcUpdate") && has_cap("npcWait"));
            CHECK(!has_cap("npcFollow"));

            const auto serial = codec.opening().serial;
            // Refuses npcFollow when CompanionOrders is off; opening stays alive.
            auto denied = codec.command(scene, make_cmd("npcFollow", serial, 1));
            CHECK(denied.host == Host::none && !denied.closed);
            // Refuses wrong token, wrong opening serial, replayed request, and extra fields.
            CHECK(codec.command(scene, make_cmd("npcDiary", serial, 2, "wrong-tok")).host == Host::none);
            CHECK(codec.command(scene, make_cmd("npcDiary", serial + 99, 2)).host == Host::none);
            CHECK(codec.command(scene, make_cmd("npcDiary", serial, 1)).host == Host::none);
            CHECK(codec.command(scene, make_cmd("npcDiary", serial, 2, token, R"(,"extra":1)")).host == Host::none);
            // Accepts npcDiary with valid opening/token and revokes cleanly.
            auto diary_ev = codec.command(scene, make_cmd("npcDiary", serial, 3));
            CHECK(diary_ev.host == Host::write_diary && diary_ev.closed);
            // Stale opening cannot dispatch again.
            CHECK(codec.command(scene, make_cmd("npcUpdate", serial, 4)).host == Host::none);
        }

        // Update NPC, Wait Here, and opt-in Follow Me (CompanionOrders=true) each route cleanly.
        for (const auto& [action_name, expected_host] : {
                 std::pair<std::string_view, Host>{"npcUpdate", Host::update_npc},
                 std::pair<std::string_view, Host>{"npcWait", Host::wait_here},
                 std::pair<std::string_view, Host>{"npcFollow", Host::follow_player}}) {
            Codec codec;
            CHECK(codec.ready(ready_msg, "n1"));
            Codec::Permissions perms{};
            perms.chat = true; perms.dashboard = true;
            perms.write_diary = true; perms.update_npc = true; perms.wait_here = true; perms.follow_player = true;
            const auto opened = codec.open(scene, wheel_owner.token(), token, rows, perms, true);
            CHECK(!opened.empty());
            const auto parsed = synth::json::parse(opened);
            const auto& caps = parsed.find("capabilities")->as_array();
            CHECK(std::ranges::any_of(caps, [](const auto& v) { return v.is_string() && v.as_string() == "npcFollow"; }));
            const auto serial = codec.opening().serial;
            const auto ev = codec.command(scene, make_cmd(action_name, serial, 1));
            CHECK(ev.host == expected_host && ev.closed);
        }

        // Game-thread actor revalidation: dead actor or changed scene revokes without dispatching.
        {
            Codec codec;
            CHECK(codec.ready(ready_msg, "n1"));
            Codec::Permissions perms{};
            perms.chat = true; perms.write_diary = true; perms.update_npc = true; perms.wait_here = true; perms.follow_player = true;
            CHECK(!codec.open(scene, wheel_owner.token(), token, rows, perms, true).empty());
            const auto serial = codec.opening().serial;
            const auto dead_scene = make_scene(gen, false);
            const auto ev = codec.command(dead_scene, make_cmd("npcDiary", serial, 1));
            CHECK(ev.host == Host::none && ev.closed);
        }
        {
            Codec codec;
            CHECK(codec.ready(ready_msg, "n1"));
            Codec::Permissions perms{};
            perms.chat = true; perms.write_diary = true; perms.update_npc = true; perms.wait_here = true; perms.follow_player = true;
            CHECK(!codec.open(scene, wheel_owner.token(), token, rows, perms, true).empty());
            const auto serial = codec.opening().serial;
            const auto moved_scene = make_scene(gen, true, 0x200);
            const auto ev = codec.command(moved_scene, make_cmd("npcFollow", serial, 1));
            CHECK(ev.host == Host::none && ev.closed);
        }

        // Wheel-only commands cannot fire once transitioned into chat.
        {
            Codec codec;
            CHECK(codec.ready(ready_msg, "n1"));
            Codec::Permissions perms{};
            perms.chat = true; perms.write_diary = true; perms.update_npc = true; perms.wait_here = true; perms.follow_player = true;
            CHECK(!codec.open(scene, wheel_owner.token(), token, rows, perms, true).empty());
            const auto wheel_serial = codec.opening().serial;
            const auto chat_ev = codec.command(scene, make_cmd("chat", wheel_serial, 1));
            CHECK(!chat_ev.closed && !chat_ev.receive.empty());
            const auto chat_serial = codec.opening().serial;
            CHECK(chat_serial != wheel_serial);
            CHECK(codec.command(scene, make_cmd("npcDiary", chat_serial, 2)).host == Host::none);
            CHECK(codec.command(scene, make_cmd("npcUpdate", chat_serial, 3)).host == Host::none);
            CHECK(codec.command(scene, make_cmd("npcWait", chat_serial, 4)).host == Host::none);
            CHECK(codec.command(scene, make_cmd("npcFollow", chat_serial, 5)).host == Host::none);
        }

        // Direct MenuBridge::wheel_target revalidation.
        {
            synth::core::MenuBridge bridge;
            const std::array<std::uint32_t, 1> forms{0x1A4D7};
            const auto opening = bridge.open(scene, wheel_owner.token(), forms);
            CHECK(opening.has_value());
            const auto resolved = bridge.wheel_target(scene, *opening);
            CHECK(resolved && resolved->form == 0x1A4D7 && resolved->base == 0x1A4D7);
            const auto dead_scene = make_scene(gen, false);
            CHECK(!bridge.wheel_target(dead_scene, *opening).has_value());
        }

        // Wheel Activate / Other -> Deactivate permissions, real active/dead state, and target revalidation.
        {
            Codec codec;
            CHECK(codec.ready(ready_msg, "n1"));
            // Inactive NPC wheel: NPC AI permissions revoked; Activate + global master-menu permissions preserved.
            Codec::Permissions perms{};
            perms.chat = false; perms.send = false; perms.activate = true; perms.deactivate = false;
            perms.portrait = false; perms.write_diary = false; perms.update_npc = false;
            perms.wait_here = false; perms.follow_player = false; perms.read_profile = false;
            perms.dashboard = true; perms.settings = true; perms.background_life = true;
            perms.player_diary = true; perms.narrator_diary = true;
            const auto open_inactive = codec.open(scene, wheel_owner.token(), token, rows, perms, true, "Sanctuary", false, false, false);
            CHECK(!open_inactive.empty());
            const auto parsed_inactive = synth::json::parse(open_inactive);
            const auto* npc_obj = parsed_inactive.find("npc");
            CHECK(npc_obj && npc_obj->find("active") && !npc_obj->find("active")->as_bool());
            CHECK(npc_obj->find("dead") && !npc_obj->find("dead")->as_bool());
            const auto* caps = parsed_inactive.find("capabilities");
            CHECK(caps && caps->is_array());
            const auto has_cap = [&](std::string_view name) {
                return std::ranges::any_of(caps->as_array(), [&](const auto& v) { return v.is_string() && v.as_string() == name; });
            };
            CHECK(has_cap("npcActivate") && has_cap("settings") && has_cap("browserHome") &&
                  has_cap("backgroundLife") && has_cap("diary.player") && has_cap("diary.narrator"));
            CHECK(!has_cap("chat") && !has_cap("npcPortrait") && !has_cap("npcDiary") &&
                  !has_cap("npcUpdate") && !has_cap("npcWait") && !has_cap("npcFollow") &&
                  !has_cap("npcDeactivate") && !has_cap("profileRefresh"));
            const auto serial = codec.opening().serial;
            // All NPC AI wheel commands are refused host-side for an inactive NPC without closing the wheel.
            std::uint64_t req = 1;
            for (const std::string_view denied_action : {"chat", "npcPortrait", "npcDiary", "npcUpdate", "npcWait", "npcFollow", "npcDeactivate"}) {
                const auto ev = codec.command(scene, make_cmd(denied_action, serial, req++));
                CHECK(ev.host == Host::none && !ev.closed && ev.receive.empty());
            }
            // Global master-menu actions (bglRead, diaryRead) still work while the inactive wheel is open.
            const auto bgl_ev = codec.command(scene, make_cmd("bglRead", serial, req++, token, R"(,"direction":"roster")"));
            CHECK(bgl_ev.life.has_value() && !bgl_ev.closed);
            const auto diary_ev = codec.command(scene, make_cmd("diaryRead", serial, req++, token, R"(,"role":"player","diarist":0,"offset":0,"contract":2)"));
            CHECK(diary_ev.diary.has_value() && !diary_ev.closed);
            // Activate accepted when actor is alive and present.
            const auto act_ev = codec.command(scene, make_cmd("npcActivate", serial, req++));
            CHECK(act_ev.host == Host::activate && act_ev.closed);
        }
        {
            Codec codec;
            CHECK(codec.ready(ready_msg, "n1"));
            Codec::Permissions perms{};
            perms.chat = true; perms.activate = true; perms.deactivate = true; perms.dashboard = true;
            const auto open_active = codec.open(scene, wheel_owner.token(), token, rows, perms, true, "Sanctuary", true, true, false);
            CHECK(!open_active.empty());
            const auto parsed_active = synth::json::parse(open_active);
            const auto* npc_obj = parsed_active.find("npc");
            CHECK(npc_obj && npc_obj->find("active") && npc_obj->find("active")->as_bool());
            CHECK(npc_obj->find("follower") && npc_obj->find("follower")->as_bool());
            const auto* caps = parsed_active.find("capabilities");
            CHECK(caps && std::ranges::any_of(caps->as_array(), [](const auto& v) { return v.is_string() && v.as_string() == "npcDeactivate"; }));
            const auto serial = codec.opening().serial;
            const auto deact_ev = codec.command(scene, make_cmd("npcDeactivate", serial, 1));
            CHECK(deact_ev.host == Host::deactivate && deact_ev.closed);
        }
        {
            // Dead actor before npcActivate or npcDeactivate is revoked without dispatching host action.
            Codec codec;
            CHECK(codec.ready(ready_msg, "n1"));
            Codec::Permissions perms{};
            perms.chat = true; perms.activate = true; perms.deactivate = true;
            CHECK(!codec.open(scene, wheel_owner.token(), token, rows, perms, true, "Sanctuary", false, true, false).empty());
            const auto serial = codec.opening().serial;
            const auto dead_scene = make_scene(gen, false);
            const auto deact_dead = codec.command(dead_scene, make_cmd("npcDeactivate", serial, 1));
            CHECK(deact_dead.host == Host::none && deact_dead.closed);
        }
        {
            // SYNTHControl untargeted opening: npc is null, master-menu shortcuts stay enabled.
            const auto* control_setting = synth::ui::find_setting("Hotkeys", "SYNTHControl");
            CHECK(control_setting != nullptr);
            CHECK(control_setting->kind == synth::ui::SettingKind::keybind);
            CHECK(control_setting->minimum == 0.0 && control_setting->maximum == 255.0);
            const std::string_view control_help{control_setting->help};
            CHECK(control_help.find("PrismaUI") != std::string_view::npos);
            CHECK(control_help.find("F4SE Menu Framework") != std::string_view::npos);

            Codec codec;
            CHECK(codec.ready(ready_msg, "n1"));
            Codec::Permissions perms{};
            perms.chat = true; perms.send = true; perms.narrator = true;
            perms.dashboard = true; perms.settings = true; perms.background_life = true;
            perms.player_diary = true; perms.narrator_diary = true; perms.npc_diary = true;
            const auto open_untargeted = codec.open(scene, wheel_owner.token(), token, {}, perms, true, "Sanctuary");
            CHECK(!open_untargeted.empty());
            const auto parsed_untargeted = synth::json::parse(open_untargeted);
            const auto* npc_val = parsed_untargeted.find("npc");
            CHECK(npc_val && npc_val->is_null());
            const auto* caps = parsed_untargeted.find("capabilities");
            CHECK(caps && caps->is_array());
            const auto has_cap = [&](std::string_view name) {
                return std::ranges::any_of(caps->as_array(), [&](const auto& v) { return v.is_string() && v.as_string() == name; });
            };
            CHECK(has_cap("chat") && has_cap("settings") && has_cap("browserHome") && has_cap("plugins") &&
                  has_cap("serverPlayer") && has_cap("backgroundLife") && has_cap("diary.player") &&
                  has_cap("diary.narrator"));
            const auto serial = codec.opening().serial;
            const auto bgl_ev = codec.command(scene, make_cmd("bglRead", serial, 1, token, R"(,"direction":"roster")"));
            CHECK(bgl_ev.life.has_value() && !bgl_ev.closed);
            const auto chat_ev = codec.command(scene, make_cmd("chat", serial, 2));
            CHECK(!chat_ev.closed && !chat_ev.receive.empty());
            const auto chat_msg = synth::json::parse(chat_ev.receive.front());
            const auto* chat_caps = chat_msg.find("capabilities");
            CHECK(chat_caps && chat_caps->is_array());
            CHECK(std::ranges::any_of(chat_caps->as_array(), [](const auto& v) { return v.is_string() && v.as_string() == "narrator"; }));
            CHECK(std::ranges::any_of(chat_caps->as_array(), [](const auto& v) { return v.is_string() && v.as_string() == "send"; }));

            Codec settings_codec;
            CHECK(settings_codec.ready(ready_msg, "n1"));
            CHECK(!settings_codec.open(scene, wheel_owner.token(), token, {}, perms, true, "Sanctuary").empty());
            const auto settings_ev = settings_codec.command(scene, make_cmd("settings", settings_codec.opening().serial, 1));
            CHECK(settings_ev.settings && settings_ev.closed);
        }
        {
            // Untargeted chat: Audience control, untargetedSend (NARRATOR/INJECTION_LOG/Everyone),
            // initialChat capability, and masterMenu return from Chat.
            Codec codec;
            CHECK(codec.ready(ready_msg, "n1"));
            Codec::Permissions perms{};
            perms.chat = true; perms.send = true; perms.controls = true; perms.advanced = true;
            perms.initial_chat = true; perms.info_hud = true; perms.dashboard = true;
            const auto opened = codec.open(scene, wheel_owner.token(), token, {}, perms, true, "Sanctuary",
                                           false, true, false, "1.0.0", {}, true);
            CHECK(!opened.empty());
            const auto parsed_open = synth::json::parse(opened);
            CHECK(parsed_open.find("infoHudVisible") && parsed_open.find("infoHudVisible")->as_bool());
            const auto& open_caps = parsed_open.find("capabilities")->as_array();
            CHECK(std::ranges::any_of(open_caps, [](const auto& v) { return v.is_string() && v.as_string() == "initialChat"; }));
            CHECK(std::ranges::any_of(open_caps, [](const auto& v) { return v.is_string() && v.as_string() == "infoHud"; }));

            // Enter untargeted chat.
            const auto wheel_serial = codec.opening().serial;
            const auto chat_ev = codec.command(scene, make_cmd("chat", wheel_serial, 1));
            CHECK(!chat_ev.closed && !chat_ev.receive.empty());
            const auto chat_serial = codec.opening().serial;

            // Publish controls including NARRATOR, INJECTION_LOG, and audience="normal".
            Codec::Controls ctrls;
            ctrls.mode = "STANDARD";
            ctrls.model = "standard";
            ctrls.audience = "normal";
            ctrls.modes = {{"STANDARD", "Standard", "Conversation"}, {"NARRATOR", "Narrator", "Narration"},
                           {"INJECTION_LOG", "Injection Log", "Context Injection"}};
            ctrls.models = {{"standard", "Standard", ""}};
            const auto ctrl_msg = codec.controls(ctrls);
            CHECK(!ctrl_msg.empty());
            const auto parsed_ctrl = synth::json::parse(ctrl_msg);
            CHECK(parsed_ctrl.find("audience") && parsed_ctrl.find("audience")->as_string() == "normal");

            // Switch audience to "everyone" from Chat Advanced drawer.
            const auto aud_ev = codec.command(scene, make_cmd("controlSet", chat_serial, 2, token,
                R"(,"setting":"audience","value":"everyone")"));
            CHECK(!aud_ev.closed && aud_ev.control && aud_ev.control->setting == "audience" &&
                  aud_ev.control->value == "everyone");
            ctrls.audience = "everyone";
            ctrls.pending = false;
            CHECK(!codec.controls(ctrls).empty());

            // Submit untargetedSend cleanly in Everyone/NARRATOR/INJECTION_LOG mode.
            const auto send_ev = codec.command(scene, make_cmd("untargetedSend", chat_serial, 3, token,
                R"(,"text":"Hello everyone")"));
            CHECK(!send_ev.closed && send_ev.dispatch &&
                  send_ev.dispatch->command.action == synth::core::MenuBridge::Action::untargeted_send &&
                  send_ev.dispatch->command.text == "Hello everyone");
            const auto finished = codec.finish_send(scene, *send_ev.dispatch, Codec::Decision::accepted);
            CHECK(!finished.empty());

            // Click SYNTH Chat header to return to Master Menu without closing the session.
            const auto back_ev = codec.command(scene, make_cmd("masterMenu", chat_serial, 4));
            CHECK(!back_ev.closed && !back_ev.receive.empty());
            const auto back_msg = synth::json::parse(back_ev.receive.front());
            CHECK(back_msg.find("type") && back_msg.find("type")->as_string() == "masterMenuSetState");
            CHECK(back_msg.find("openMaster") && back_msg.find("openMaster")->as_bool());
            CHECK(codec.opening().serial != chat_serial);
        }
    }
    std::cout << "input tests passed\n";
} catch (const std::exception& e) { std::cerr << e.what() << '\n'; return 1; }
