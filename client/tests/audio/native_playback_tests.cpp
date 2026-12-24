// Compile with fake_windows before the SDK include path. No device, DLL, game or provider is used.
#include "audio/native_playback.hpp"
#include "net/fake_http.hpp"
#include "client/save_checkpoint.hpp"
#include "client/speech_delivery.hpp"
#include "fallout/fake_fallout_runtime.hpp"
#include <iostream>
#include <stdexcept>

using namespace synth;
#define CHECK(value) do { if (!(value)) throw std::runtime_error{#value}; } while (false)

namespace {
std::shared_ptr<const std::vector<std::byte>> wave(unsigned channels = 1) {
    auto bytes = std::make_shared<std::vector<std::byte>>(76);
    const auto tag = [&](std::size_t at, const char* text) {
        for (std::size_t i = 0; i != 4; ++i) (*bytes)[at+i] = static_cast<std::byte>(text[i]);
    };
    const auto number = [&](std::size_t at, std::uint32_t value, std::size_t size) {
        for (std::size_t i = 0; i != size; ++i) (*bytes)[at+i] = static_cast<std::byte>((value >> (i*8)) & 0xFF);
    };
    tag(0,"RIFF"); number(4,68,4); tag(8,"WAVE"); tag(12,"fmt "); number(16,16,4);
    number(20,1,2); number(22,channels,2); number(24,16000,4); number(28,32000*channels,4);
    number(32,2*channels,2); number(34,16,2); tag(36,"data"); number(40,32,4);
    return bytes;
}
audio::NativeClip clip(const core::CancellationToken& token, std::string utterance = "utterance") {
    audio::NativeClip result;
    result.generation = token.generation().value(); result.request_id="request"; result.turn_id="turn";
    result.utterance_id=std::move(utterance); result.speaker_id="0x00000101";
    result.bytes=wave(); result.cancellation=token;
    result.speech_owner=runtime::RuntimeSpeechOwner{result.generation,result.request_id,result.turn_id,
        result.utterance_id,{0x101,"Fallout4.esm","save:a"},token};
    return result;
}
bool pump_until(audio::NativeAudioPlayback& playback, std::uint64_t generation,
                const audio::SpeechOwnerPump& callback, bool want_started) {
    for (unsigned i=0;i<100000;++i) {
        if (!playback.pump(generation,callback)) return false;
        if (want_started && playback.active_frame()) return true;
        if (!want_started && playback.idle()) return true;
        std::this_thread::yield();
    }
    throw std::runtime_error{"fake engine did not become ready"};
}
bool pump_until_spatial_pending(audio::NativeAudioPlayback& playback, std::uint64_t generation,
                                const audio::SpeechOwnerPump& callback) {
    for(unsigned i=0;i<100000;++i) {
        if(!playback.pump(generation,callback)) return false;
        if(playback.active_spatial_request(generation)) return true;
        std::this_thread::yield();
    }
    throw std::runtime_error{"fake spatial voice did not become pending"};
}
std::size_t position(std::string_view event) {
    const auto it=std::find(fake_xaudio::events.begin(),fake_xaudio::events.end(),event);
    CHECK(it!=fake_xaudio::events.end());
    return static_cast<std::size_t>(it-fake_xaudio::events.begin());
}
bool close(float left, float right) { return std::abs(left-right)<0.0001F; }
// Correlated native v2 replies: init grants native turns; every other event pops one scripted status list.
struct ScriptedTransport final : client::IHttpTransport {
    std::vector<std::string> types;
    std::deque<std::vector<protocol_native::Status>> statuses;
    std::deque<std::string> ends;
    bool empty_body{};
    bool delivery_receipts{}; // The init ACK grants only ordinary delivery receipts instead of native_turn.
    bool reply{}; // Input requests stream one enrolled NPC line before their scripted statuses.
    std::function<void()> dispatched; // Simulates a player cancellation while an input request is in flight.
    bool timeout{}; // Simulates a dispatched input request whose response never arrives.
    client::HttpResult send(const client::HttpRequest& request, const client::Cancelled&) override {
        const auto event=json::parse(request.body);
        types.push_back(protocol_native::text(event,"type"));
        if(dispatched && types.back()=="input_text") dispatched();
        if(timeout && types.back()=="input_text") return {client::TransportFailure::timeout,{}};
        if(empty_body && types.back()!="init") return {client::TransportFailure::none,{200,"application/json","{}"}};
        const auto line=[&](std::string type,json::Value payload) {
            return json::write(json::Value{protocol_native::object({
                {"schema","synth.response.line.v2"},{"protocol_version",std::uint64_t{2}},{"type",type},{"line_id",type},
                {"request_id",protocol_native::text(event,"request_id")},{"turn_id",protocol_native::text(event,"turn_id")},
                {"generation",protocol_native::integer(event,"generation")},{"game","fo4"},
                {"runtime_variant",protocol_native::text(event,"runtime_variant")},{"payload",std::move(payload)},
                {"context_sequence",protocol_native::integer(event,"context_sequence")}})})+"\n";
        };
        auto body=line("response_start",json::Value{protocol_native::object({{"server_version","test"}})});
        std::string end{"complete"};
        if(types.back()=="init") body+=line("status",json::Value{protocol_native::object({{"code","init_accepted"},
            {delivery_receipts ? "delivery_receipts" : "native_turn",true}})});
        else {
            CHECK(!statuses.empty() && !ends.empty());
            if(reply && (types.back()=="input_text" || types.back()=="input_audio"))
                body+=line("dialogue",json::Value{protocol_native::object({{"speaker",json::Value{protocol_native::object({
                    {"form_id","0x00002F25"},{"origin_plugin","Fallout4.esm"},{"playthrough_id","save-001"},{"display_name","Piper"}})}},
                    {"text","Line"},{"receipt_required",true}})});
            for(std::size_t index=0;const auto& status:statuses.front()) {
                auto payload=protocol_native::object({{"code",status.code}});
                if(!status.detail.empty()) payload.emplace_back("detail",status.detail);
                auto encoded=line("status",json::Value{std::move(payload)});
                const auto id=encoded.find("\"line_id\":\"status\"");
                if(id!=std::string::npos) encoded.replace(id,18,"\"line_id\":\"status-"+std::to_string(index++)+"\"");
                body+=encoded;
            }
            statuses.pop_front(); end=std::move(ends.front()); ends.pop_front();
        }
        body+=line("response_end",json::Value{protocol_native::object({{"status",end}})});
        return {client::TransportFailure::none,{200,"application/x-ndjson",std::move(body)}};
    }
    void cancel_all() noexcept override {}
};
audio::SpatialPlaybackSettings spatial_settings() { return {0.8F,1.0,100.0,200.0,1.0,1.0,false}; }
audio::NativeClip spatial_clip(const core::CancellationToken& token, unsigned channels = 1) {
    auto value = clip(token); value.bytes = wave(channels); value.spatial = spatial_settings(); return value;
}
}

int main() try {
    const auto generation=core::RuntimeGeneration::initial();
    {
        fake_xaudio::reset(); core::CancellationSource cancellation{generation};
        audio::NativeAudioPlayback playback;
        const audio::SpeechOwnerPump owner=[&](const auto& value,bool discard) {
            (void)playback.idle(); // Reentrant queue inspection proves actor callback is outside playback lock.
            fake_xaudio::events.push_back(discard?"discard":value?"owner":"release"); return true;
        };
        CHECK(playback.enqueue(clip(cancellation.token())));
        CHECK(pump_until(playback,generation.value(),owner,true));
        CHECK(position("owner")<position("start"));
        playback.set_paused(true); fake_xaudio::events.clear();
        CHECK(playback.pump(generation.value(),owner));
        CHECK(!playback.active_frame() && fake_xaudio::events==std::vector<std::string>{"owner"});
        playback.set_paused(false); CHECK(fake_xaudio::events==std::vector<std::string>{"owner"});
        CHECK(playback.pump(generation.value(),owner)); CHECK(position("owner")<position("start"));
        fake_xaudio::events.clear(); fake_xaudio::voice->queued=0;
        CHECK(playback.pump(generation.value(),owner) && playback.idle());
        CHECK(position("destroy")<position("release"));
        CHECK(playback.enqueue(clip(cancellation.token(),"cancel")));
        CHECK(pump_until(playback,generation.value(),owner,true));
        fake_xaudio::events.clear(); cancellation.cancel();
        CHECK(playback.pump(generation.value(),owner) && playback.idle());
        CHECK(position("destroy")<position("release"));
    }
    for (int failure=0;failure<5;++failure) {
        fake_xaudio::reset(); core::CancellationSource cancellation{generation};
        audio::NativeAudioPlayback playback;
        bool admission_called{};
        const audio::SpeechOwnerPump owner=[&](const auto& value,bool) {
            fake_xaudio::events.push_back(value?"owner":"release");
            if(value) {
                admission_called=true;
                if(failure==0) return false;
                if(failure==3) cancellation.cancel(); // Candidate changed after admission, before audio commit.
                if(failure==4) throw std::runtime_error{"admission exception"};
            }
            return true;
        };
        fake_xaudio::fail_create=failure==1; fake_xaudio::fail_start=failure==2;
        CHECK(playback.enqueue(clip(cancellation.token())));
        const auto result=pump_until(playback,generation.value(),owner,false);
        CHECK(admission_called && !playback.active_frame());
        if(failure!=3) CHECK(!result);
        CHECK(position("owner")<position("release"));
        if(failure==2) CHECK(position("destroy")<position("release"));
        if(failure==0 || failure==3 || failure==4)
            CHECK(std::find(fake_xaudio::events.begin(),fake_xaudio::events.end(),"start")==fake_xaudio::events.end());
    }
    {
        fake_xaudio::reset(); core::CancellationSource cancellation{generation};
        audio::NativeAudioPlayback playback;
        const audio::SpeechOwnerPump owner=[](const auto& value,bool discard) {
            fake_xaudio::events.push_back(discard?"discard":value?"owner":"release"); return true;
        };
        CHECK(playback.enqueue(clip(cancellation.token())));
        CHECK(pump_until(playback,generation.value(),owner,true));
        fake_xaudio::events.clear(); CHECK(playback.stop_on_game_thread(owner));
        CHECK(playback.idle() && position("destroy")<position("release"));
        CHECK(!playback.enqueue(clip(cancellation.token(),"late")));
        fake_xaudio::events.clear();
        CHECK(playback.pump(generation.value(),owner));
        CHECK(playback.stop_on_game_thread(owner,true));
        CHECK(fake_xaudio::events.empty()); // A retired session cannot clear a newly adopted owner's state.
    }
    {
        fake_xaudio::reset(); core::CancellationSource cancellation{generation};
        audio::NativeAudioPlayback playback;
        const audio::SpeechOwnerPump owner=[](const auto& value,bool discard) {
            fake_xaudio::events.push_back(discard?"discard":value?"owner":"release"); return true;
        };
        CHECK(playback.enqueue(clip(cancellation.token(),"load")));
        CHECK(pump_until(playback,generation.value(),owner,true));
        fake_xaudio::events.clear(); CHECK(playback.stop_on_game_thread(owner,true));
        CHECK(playback.idle() && position("destroy")<position("discard"));
    }
    {
        fake_xaudio::reset(); core::CancellationSource cancellation{generation};
        audio::NativeAudioPlayback playback;
        const audio::SpeechOwnerPump reject_npc=[](const auto& value,bool) {
            fake_xaudio::events.push_back(value?"owner":"release"); return !value;
        };
        auto player=clip(cancellation.token(),"player");
        player.speaker_id="0x00000014"; player.speech_owner->speaker.form_id=0x14;
        CHECK(playback.enqueue(std::move(player)));
        CHECK(pump_until(playback,generation.value(),reject_npc,true));
        CHECK(std::find(fake_xaudio::events.begin(),fake_xaudio::events.end(),"owner")==fake_xaudio::events.end());
        fake_xaudio::voice->queued=0; CHECK(playback.pump(generation.value(),reject_npc));
        CHECK(playback.idle());
        auto unresolved=clip(cancellation.token(),"unresolved"); unresolved.speech_owner.reset();
        fake_xaudio::events.clear(); CHECK(playback.enqueue(std::move(unresolved)));
        CHECK(!playback.pump(generation.value(),reject_npc));
        CHECK(playback.idle() && fake_xaudio::events.empty());
    }
    {
        fake_xaudio::reset(); core::CancellationSource cancellation{generation};
        audio::NativeAudioPlayback playback;
        bool admit=true;
        const audio::SpeechOwnerPump owner=[&](const auto& value,bool) {
            fake_xaudio::events.push_back(value?"owner":"release"); return !value || admit;
        };
        CHECK(playback.enqueue(clip(cancellation.token())));
        CHECK(pump_until(playback,generation.value(),owner,true));
        fake_xaudio::events.clear(); admit=false;
        CHECK(!playback.pump(generation.value(),owner) && playback.idle());
        CHECK(position("owner")<position("destroy") && position("destroy")<position("release"));
    }
    {
        const auto settings = spatial_settings();
        audio::Pose listener{{0,0,0},{0,1,0},{0,0,1},1};
        const auto right = audio::spatial_mix(settings,{100,0,0},listener,false);
        CHECK(right && close(right->pan,1.0F) && close(right->volume,0.4F));
        listener.forward={0,-1,0};
        const auto turned = audio::spatial_mix(settings,{100,0,0},listener,false);
        CHECK(turned && close(turned->pan,-1.0F) && close(turned->volume,0.4F));
        listener.position={100,0,0};
        const auto near = audio::spatial_mix(settings,{100,0,0},listener,false);
        CHECK(near && close(near->pan,0.0F) && close(near->volume,0.8F));
        const auto far = audio::spatial_mix(settings,{300,0,0},listener,false);
        CHECK(far && close(far->volume,0.0F));
        const auto interior = audio::spatial_mix(settings,{200,0,0},listener,true);
        CHECK(interior && close(interior->volume,0.0F));
        auto inverted = settings; inverted.invert_heading=true;
        CHECK(close(audio::spatial_mix(inverted,{200,0,0},listener,false)->pan,1.0F));
        listener.forward={0,0,0}; CHECK(!audio::spatial_mix(settings,{200,0,0},listener,false));
        listener.forward={0,1,0};
        CHECK(!audio::spatial_mix(settings,{std::numeric_limits<double>::quiet_NaN(),0,0},listener,false));
        auto invalid=settings; invalid.base_volume=std::numeric_limits<float>::quiet_NaN();
        CHECK(!audio::spatial_mix(invalid,{0,0,0},listener,false));
        CHECK(!audio::point_source_matrix(1,2,4,0.0F)); // Mask/count mismatch.
        CHECK(!audio::point_source_matrix(1,2,0x30,0.0F)); // Rear-only pair is not a front stereo layout.
        CHECK(!audio::point_source_matrix(3,2,3,0.0F)); // Unsupported multichannel TTS fails closed.
        CHECK(!audio::point_source_matrix(1,1,0x8,0.0F)); // LFE is not full-range mono dialogue.
        CHECK(!audio::point_source_matrix(1,1,0x80000000,0.0F));
        const auto mono_output = audio::point_source_matrix(2,1,4,1.0F);
        CHECK(mono_output && *mono_output==std::vector<float>({0.5F,0.5F}));
    }
    for (unsigned channels : {1U,2U}) {
        fake_xaudio::reset(); core::CancellationSource cancellation{generation};
        audio::NativeAudioPlayback playback;
        const audio::SpeechOwnerPump owner=[](const auto&,bool) { return true; };
        CHECK(playback.enqueue(spatial_clip(cancellation.token(),channels)));
        CHECK(pump_until_spatial_pending(playback,generation.value(),owner));
        CHECK(close(fake_xaudio::volume,0.0F) && fake_xaudio::start_samples.empty() && !playback.active_frame());
        fake_xaudio::voice->advance(4);
        CHECK(fake_xaudio::voice->samples_played==0); // Submitted waiting audio cannot consume the first words.
        const auto request=playback.active_spatial_request(generation.value()); CHECK(request);
        CHECK(playback.set_spatial_mix(*request,audio::SpatialMix{0.4F,-1.0F},generation.value()));
        CHECK(close(fake_xaudio::volume,0.4F) && fake_xaudio::matrix_source_channels==channels);
        CHECK(fake_xaudio::start_samples==std::vector<std::uint64_t>{0} && playback.active_frame());
        const float source_weight=1.0F/static_cast<float>(channels);
        CHECK(close(fake_xaudio::matrix[0],source_weight) && close(fake_xaudio::matrix[channels],0.0F));
        const auto input=channels==1 ? std::vector<float>{2.0F} : std::vector<float>{2.0F,6.0F};
        auto rendered=fake_xaudio::render(input);
        CHECK(close(rendered[0],channels==1 ? 0.8F : 1.6F) && close(rendered[1],0.0F));
        CHECK(playback.set_spatial_mix(*request,audio::SpatialMix{0.8F,1.0F},generation.value()));
        CHECK(close(fake_xaudio::volume,0.8F) && close(fake_xaudio::matrix[0],0.0F) &&
              close(fake_xaudio::matrix[channels],source_weight));
        if(channels==2) CHECK(close(fake_xaudio::matrix[1],0.0F) && close(fake_xaudio::matrix[3],0.5F));
        rendered=fake_xaudio::render(input);
        CHECK(close(rendered[0],0.0F) && close(rendered[1],channels==1 ? 1.6F : 3.2F));
        CHECK(fake_xaudio::start_samples.size()==1); // A live mix update does not restart the source.
        fake_xaudio::voice->advance(4);
        CHECK(playback.set_spatial_mix(*request,std::nullopt,generation.value()));
        CHECK(!fake_xaudio::voice->running && !playback.active_frame());
        fake_xaudio::voice->advance(4); CHECK(fake_xaudio::voice->samples_played==4);
        CHECK(playback.set_spatial_mix(*request,audio::SpatialMix{0.8F,0.0F},generation.value()));
        CHECK(close(fake_xaudio::volume,0.8F)); // Missing-pose recovery does not compound attenuation.
        CHECK(fake_xaudio::start_samples==std::vector<std::uint64_t>({0,4}));
        auto wrong=*request; ++wrong.playback_token;
        CHECK(!playback.set_spatial_mix(wrong,audio::SpatialMix{0.2F,0.0F},generation.value()));
        wrong=*request; wrong.owner.speaker.playthrough_id="another-save";
        CHECK(!playback.set_spatial_mix(wrong,audio::SpatialMix{0.2F,0.0F},generation.value()));
        wrong=*request; wrong.owner.turn_id="different-turn";
        CHECK(!playback.set_spatial_mix(wrong,audio::SpatialMix{0.2F,0.0F},generation.value()));
        CHECK(!playback.set_spatial_mix(*request,audio::SpatialMix{0.2F,0.0F},generation.value()+1));
        CHECK(!playback.active_spatial_request(generation.value()+1));
        CHECK(!playback.set_spatial_mix(*request,audio::SpatialMix{0.2F,std::numeric_limits<float>::quiet_NaN()},generation.value()));
        CHECK(close(fake_xaudio::volume,0.8F));
        playback.set_paused(true);
        CHECK(!playback.active_spatial_request(generation.value()));
        CHECK(!playback.set_spatial_mix(*request,audio::SpatialMix{0.2F,0.0F},generation.value()));
        playback.set_paused(false); CHECK(playback.pump(generation.value(),owner));
        CHECK(playback.active_spatial_request(generation.value()));
        CHECK(!fake_xaudio::voice->running); // Resume waits for fresh current pose rather than the old matrix.
        CHECK(playback.set_spatial_mix(*request,audio::SpatialMix{0.8F,0.0F},generation.value()));
        fake_xaudio::voice->queued=0;
        CHECK(!playback.set_spatial_mix(*request,audio::SpatialMix{0.2F,0.0F},generation.value()));
        CHECK(playback.pump(generation.value(),owner) && playback.idle());
        CHECK(!playback.set_spatial_mix(*request,audio::SpatialMix{0.2F,0.0F},generation.value()));
        CHECK(playback.enqueue(spatial_clip(cancellation.token(),channels)));
        CHECK(pump_until_spatial_pending(playback,generation.value(),owner));
        const auto next=playback.active_spatial_request(generation.value()); CHECK(next);
        CHECK(next->playback_token!=request->playback_token && !playback.set_spatial_mix(*request,
            audio::SpatialMix{0.2F,0.0F},generation.value()));
        CHECK(playback.set_spatial_mix(*next,audio::SpatialMix{0.8F,0.0F},generation.value()));
        fake_xaudio::fail_matrix=true;
        CHECK(!playback.set_spatial_mix(*next,audio::SpatialMix{0.2F,0.0F},generation.value()));
        CHECK(!fake_xaudio::voice->running && !playback.active_frame() && !playback.active_spatial_request(generation.value()));
        fake_xaudio::fail_matrix=false;
        CHECK(!playback.set_spatial_mix(*next,audio::SpatialMix{0.8F,0.0F},generation.value()));
        CHECK(!playback.pump(generation.value(),owner) && playback.idle());
        CHECK(playback.enqueue(spatial_clip(cancellation.token(),channels)) &&
              pump_until_spatial_pending(playback,generation.value(),owner));
        const auto cancelled=playback.active_spatial_request(generation.value()); CHECK(cancelled);
        cancellation.cancel();
        CHECK(!playback.active_spatial_request(generation.value()));
        CHECK(!playback.set_spatial_mix(*cancelled,audio::SpatialMix{0.2F,0.0F},generation.value()));
        CHECK(playback.pump(generation.value(),owner) && playback.idle());
    }
    {
        fake_xaudio::reset(); core::CancellationSource cancellation{generation};
        audio::NativeAudioPlayback first,second;
        const audio::SpeechOwnerPump owner=[](const auto&,bool) { return true; };
        CHECK(first.enqueue(spatial_clip(cancellation.token())) && second.enqueue(spatial_clip(cancellation.token())));
        CHECK(pump_until_spatial_pending(first,generation.value(),owner) && pump_until_spatial_pending(second,generation.value(),owner));
        const auto request=first.active_spatial_request(generation.value()); CHECK(request);
        CHECK(!second.set_spatial_mix(*request,audio::SpatialMix{0.8F,0.0F},generation.value()));
        CHECK(first.stop_on_game_thread(owner,true));
        CHECK(!first.set_spatial_mix(*request,audio::SpatialMix{0.8F,0.0F},generation.value()));
    }
    for (unsigned channels : {1U,2U}) {
        fake_xaudio::reset(); fake_xaudio::destination_channels=6; fake_xaudio::destination_mask=0x3F;
        core::CancellationSource cancellation{generation}; audio::NativeAudioPlayback playback;
        const audio::SpeechOwnerPump owner=[](const auto&,bool) { return true; };
        CHECK(playback.enqueue(spatial_clip(cancellation.token(),channels)));
        CHECK(pump_until_spatial_pending(playback,generation.value(),owner));
        const auto request=playback.active_spatial_request(generation.value()); CHECK(request);
        CHECK(playback.set_spatial_mix(*request,audio::SpatialMix{0.8F,1.0F},generation.value()));
        CHECK(fake_xaudio::matrix.size()==channels*6 && close(fake_xaudio::matrix[0],0.0F));
        const auto rendered=fake_xaudio::render(channels==1 ? std::vector<float>{2.0F} : std::vector<float>{2.0F,6.0F});
        CHECK(close(rendered[0],0.0F) && close(rendered[1],channels==1 ? 1.6F : 3.2F));
        for(unsigned destination=2;destination<6;++destination) CHECK(close(rendered[destination],0.0F));
    }
    {
        fake_xaudio::reset(); core::CancellationSource cancellation{generation};
        audio::NativeAudioPlayback playback;
        const audio::SpeechOwnerPump owner=[](const auto&,bool) { return true; };
        auto disabled=clip(cancellation.token()); disabled.bytes=wave(2); disabled.volume=0.65F;
        CHECK(playback.enqueue(std::move(disabled)) && pump_until(playback,generation.value(),owner,true));
        CHECK(!playback.active_spatial_request(generation.value()));
        CHECK(close(fake_xaudio::volume,0.65F) && fake_xaudio::matrix.empty()); // Disabled3D stereo keeps native routing.
    }
    {
        fake_xaudio::reset(); fake_xaudio::destination_mask=0;
        core::CancellationSource cancellation{generation}; audio::NativeAudioPlayback playback;
        const audio::SpeechOwnerPump owner=[](const auto&,bool) { return true; };
        CHECK(playback.enqueue(spatial_clip(cancellation.token())));
        CHECK(!pump_until(playback,generation.value(),owner,false) && !playback.active_frame());
    }
    {
        fake_xaudio::reset(); core::CancellationSource cancellation{generation};
        audio::NativeAudioPlayback playback;
        const audio::SpeechOwnerPump owner=[](const auto&,bool) { return true; };
        CHECK(playback.enqueue(spatial_clip(cancellation.token())) && pump_until_spatial_pending(playback,generation.value(),owner));
        const auto request=playback.active_spatial_request(generation.value()); CHECK(request);
        auto stale=*request; ++stale.playback_token;
        CHECK(!playback.set_spatial_mix(stale,audio::SpatialMix{0.8F,0.0F},generation.value()));
        stale=*request; stale.owner.turn_id="foreign-turn";
        CHECK(!playback.set_spatial_mix(stale,audio::SpatialMix{0.8F,0.0F},generation.value()));
        CHECK(!playback.set_spatial_mix(*request,audio::SpatialMix{0.8F,0.0F},generation.value()+1));
        CHECK(playback.set_spatial_mix(*request,std::nullopt,generation.value()));
        fake_xaudio::voice->advance(4); CHECK(fake_xaudio::voice->samples_played==0 && fake_xaudio::start_samples.empty());
        const auto now=core::SnapshotClock::now();
        playback.set_paused(true,now);
        CHECK(!playback.set_spatial_mix(*request,audio::SpatialMix{0.8F,0.0F},generation.value()));
        CHECK(playback.pump(generation.value(),owner,nullptr,now+std::chrono::seconds{10}));
        CHECK(fake_xaudio::start_samples.empty() && fake_xaudio::voice->samples_played==0);
        playback.set_paused(false,now+std::chrono::seconds{10});
        CHECK(playback.pump(generation.value(),owner,nullptr,now+std::chrono::seconds{10}));
        CHECK(fake_xaudio::start_samples.empty());
        CHECK(playback.set_spatial_mix(*request,audio::SpatialMix{0.8F,0.0F},generation.value(),now+std::chrono::seconds{10}));
        CHECK(fake_xaudio::start_samples==std::vector<std::uint64_t>{0} && playback.active_frame());
    }
    for(bool initially_spoken : {false,true}) {
        fake_xaudio::reset(); core::CancellationSource cancellation{generation};
        audio::NativeAudioPlayback playback;
        const audio::SpeechOwnerPump owner=[](const auto&,bool) { return true; };
        auto value=spatial_clip(cancellation.token());
        auto caption=std::make_shared<presentation::DialogueCaption>();
        caption->generation=generation.value(); caption->speaker="Test NPC"; caption->text="The complete reply stays readable.";
        caption->cancellation=cancellation.token(); value.caption=caption;
        CHECK(playback.enqueue(std::move(value)) && pump_until_spatial_pending(playback,generation.value(),owner));
        const auto request=playback.active_spatial_request(generation.value()); CHECK(request);
        if(initially_spoken) {
            CHECK(playback.set_spatial_mix(*request,audio::SpatialMix{0.8F,0.0F},generation.value()));
            fake_xaudio::voice->advance(4);
            CHECK(playback.set_spatial_mix(*request,std::nullopt,generation.value()));
        }
        fake_xaudio::voice->advance(4);
        CHECK(fake_xaudio::voice->samples_played==(initially_spoken ? 4U : 0U));
        presentation::DialogueCaptions::Caption failed;
        const auto now=core::SnapshotClock::now()+std::chrono::seconds{3};
        CHECK(!playback.pump(generation.value(),owner,&failed,now) && playback.idle());
        CHECK(failed==caption && caption->delivery->load()==presentation::DialogueDelivery::discarded && !caption->delivered());
        CHECK(fake_xaudio::start_samples.size()==(initially_spoken ? 1U : 0U));
        presentation::DialogueCaptions fallback;
        fallback.enqueue_failed(failed);
        CHECK(!failed && fallback.frame(generation.value(),{},false,now)==caption);
        CHECK(caption->delivery->load()==presentation::DialogueDelivery::reading && !caption->delivered());
        CHECK(!fallback.frame(generation.value(),{},false,now+std::chrono::seconds{31}) && caption->delivered());
        CHECK(caption->delivery->load()==presentation::DialogueDelivery::text_complete);
        CHECK(playback.enqueue(spatial_clip(cancellation.token())) && pump_until_spatial_pending(playback,generation.value(),owner));
        const auto next=playback.active_spatial_request(generation.value()); CHECK(next);
        CHECK(!playback.set_spatial_mix(*request,audio::SpatialMix{0.8F,0.0F},generation.value()));
        CHECK(playback.set_spatial_mix(*next,audio::SpatialMix{0.8F,0.0F},generation.value()));
    }
    {
        fake_xaudio::reset(); core::CancellationSource cancellation{generation};
        audio::NativeAudioPlayback playback;
        const audio::SpeechOwnerPump owner=[](const auto&,bool) { return true; };
        CHECK(playback.enqueue(spatial_clip(cancellation.token())) && pump_until_spatial_pending(playback,generation.value(),owner));
        const auto request=playback.active_spatial_request(generation.value()); CHECK(request);
        CHECK(playback.stop_on_game_thread(owner,true));
        CHECK(fake_xaudio::start_samples.empty() && playback.idle());
        CHECK(!playback.set_spatial_mix(*request,audio::SpatialMix{0.8F,0.0F},generation.value()));
    }
    for(int failure=0;failure<3;++failure) {
        fake_xaudio::reset(); core::CancellationSource cancellation{generation};
        audio::NativeAudioPlayback playback;
        const audio::SpeechOwnerPump owner=[](const auto&,bool) { return true; };
        CHECK(playback.enqueue(spatial_clip(cancellation.token())) && pump_until_spatial_pending(playback,generation.value(),owner));
        const auto request=playback.active_spatial_request(generation.value()); CHECK(request);
        if(failure!=1) {
            CHECK(playback.set_spatial_mix(*request,audio::SpatialMix{0.8F,0.0F},generation.value()));
            fake_xaudio::voice->advance(4);
            fake_xaudio::fail_volume=failure==0; fake_xaudio::throw_matrix=failure==2;
        } else fake_xaudio::fail_start=true;
        CHECK(!playback.set_spatial_mix(*request,audio::SpatialMix{0.2F,1.0F},generation.value()));
        CHECK(!fake_xaudio::voice->running && !playback.active_frame());
        const auto consumed=fake_xaudio::voice->samples_played;
        fake_xaudio::voice->advance(4); CHECK(fake_xaudio::voice->samples_played==consumed);
        CHECK(!playback.active_spatial_request(generation.value()));
        CHECK(!playback.pump(generation.value(),owner) && playback.idle());
    }
    {
        // Session speech owner: captions follow turn cancellation; terminal voiced work stays silent and offline.
        runtime::FakeFalloutRuntime fallout{core::RuntimeVariant::flat};
        const auto snapshot=fallout.capture_snapshot(core::SnapshotClock::now());
        const auto current=snapshot->generation();
        client::FakeHttpServer server; client::FakeHttpTransport transport{server};
        client::SynthClient synth{transport,client::SessionOptions{.runtime_session_id="session:flat:speech",
            .runtime_variant="flat",.client_version="test",.runtime_version="1.10.163",.protocol_version=2}};
        tasks::TaskLanes network{{tasks::LaneConfig{"network",4,1,3}},1};
        std::atomic_bool terminal{};
        core::CancellationSource session{current}, turn{session.token()};
        std::atomic_size_t notices{};
        client::SpeechDelivery speech{config::Config{},{synth,network,session.token(),terminal,
            std::make_shared<diagnostics::ConversationTrace>(),[&](std::string){++notices;}}};
        const auto deliver=[&](std::string id,bool voiced) {
            protocol_native::Dialogue dialogue{protocol_native::Narrator{"narrator","Narrator"},"Line "+id};
            if(voiced) dialogue.speech=protocol_native::Speech{"utterance:"+id,"0123456789abcdef0123456789abcdef","pending",5000};
            const protocol_native::Line line{"request:dialogue:"+id,"request","turn","flat",current.value(),dialogue,2,1};
            speech.deliver(line,dialogue,snapshot,turn.token(),std::make_shared<const presentation::DialogueCaption>(
                presentation::DialogueCaption{.generation=current.value(),.speaker="Narrator",.text=dialogue.text,.cancellation=turn.token()}));
        };
        deliver("1",false);
        CHECK(!speech.captions_idle());
        turn.cancel(); (void)speech.subtitle_frame(current.value(),std::nullopt,false,core::SnapshotClock::now());
        CHECK(speech.captions_idle());
        terminal.store(true);
        deliver("2",true);
        CHECK(!speech.jobs_active() && speech.captions_idle() && notices==0 && server.requests().empty());
        // Production order: the borrowed network lane joins before the speech owner is destroyed.
        network.shutdown(tasks::ShutdownMode::cancel_pending);
    }
    {
        // Production terminal hook -> outbox -> receipt drain -> SynthClient ACK parsing -> SaveCheckpoint. Only
        // the exact accepted spoken ACK of a completed-audio receipt reaches the heard hook; tracing follows the ACK.
        runtime::FakeFalloutRuntime fallout{core::RuntimeVariant::flat};
        const auto current=fallout.capture_snapshot(core::SnapshotClock::now())->generation();
        ScriptedTransport wire;
        client::SynthClient synth{wire,client::SessionOptions{.runtime_session_id="session:flat:receipts",
            .runtime_variant="flat",.client_version="test",.runtime_version="1.10.163",
            .capabilities={"dialogue.native_turn","dialogue.turn_ownership"},.protocol_version=2}};
        CHECK(synth.initialize(current.value(),false).status==client::RequestStatus::complete && synth.native_turn_ready());
        tasks::TaskLanes network{{tasks::LaneConfig{"network",4,1,3}},0}; // Drained inline by run_until_idle.
        std::atomic_bool terminal{};
        core::CancellationSource session{current};
        auto trace=std::make_shared<diagnostics::ConversationTrace>();
        core::SaveContextStore store;
        CHECK(store.start_new_game([] { core::PlaythroughUuid bytes{}; bytes.fill(0x5a); return std::optional{bytes}; }).resolution==
            core::IdentityResolution::new_game);
        const auto playthrough=*store.playthrough_id();
        client::SaveCheckpoint checkpoint{&store,*store.bind(playthrough,store.lifetime()),session.token(),terminal};
        std::vector<std::uint64_t> heard;
        // The session's composition: every heard notification goes to its live checkpoint.
        client::SpeechDelivery speech{config::Config{},{synth,network,session.token(),terminal,trace,[](std::string){},
            [&](std::uint64_t value,const core::CancellationToken& token) {
                if(!token.is_cancelled()) heard.push_back(value);
                checkpoint.note_heard_receipt(value,token);
            }}};
        unsigned ordinal{};
        const auto finish=[&](bool cancelled,unsigned callbacks=1) {
            protocol_native::Dialogue dialogue{protocol_native::Identity{"0x0001A4D7","Fallout4.esm","save-001","Preston"},"Line"};
            dialogue.native_turn=true;
            const protocol_native::Line line{"request:dialogue:"+std::to_string(++ordinal),"request","turn:receipts","flat",
                current.value(),dialogue,2,1};
            core::CancellationSource owner{session.token()};
            if(cancelled) owner.cancel();
            const presentation::DialogueCaption caption{.generation=current.value(),.cancellation=owner.token(),
                .on_terminal=speech.receipt_hook(line,dialogue)};
            CHECK(caption.on_terminal);
            for(unsigned i=0;i<callbacks;++i) caption.mark_delivery(presentation::DialogueDelivery::spoken);
        };
        const auto drain=[&](std::uint64_t generation) {
            speech.pump(generation,fallout); (void)network.run_until_idle();
            std::vector<diagnostics::ConversationStage> stages;
            while(const auto record=trace->take()) stages.push_back(record->stage);
            return stages;
        };
        const auto script=[&](std::vector<protocol_native::Status> statuses,std::string end="complete") {
            wire.statuses.push_back(std::move(statuses)); wire.ends.push_back(std::move(end));
        };
        using Stage=diagnostics::ConversationStage;
        const auto receipts=[&] { return std::ranges::count(wire.types,"speech_receipt"); };

        // Context ACK parsing (and receipt owners): legacy bare completion stays complete but is not an explicit acceptance.
        const auto player=protocol_native::Identity{"0x00000014","Fallout4.esm","save-001","Sole Survivor"};
        const auto publish=[&] { return synth.publish_context(0,"save-001",player,std::nullopt,{},{},std::nullopt,{},{},{}); };
        script({{"context_accepted",""}}); CHECK(synth.context_accepted(publish()));
        script({}); auto bare=publish(); CHECK(bare.status==client::RequestStatus::complete && !synth.context_accepted(bare));
        script({{"speech_receipt_accepted","spoken"}}); CHECK(!synth.context_accepted(publish()));
        script({{"context_accepted",""},{"context_accepted",""}}); CHECK(!synth.context_accepted(publish()));
        script({{"context_accepted",""}},"error"); CHECK(!synth.context_accepted(publish()));
        CHECK(wire.statuses.empty() && std::ranges::count(wire.types,"context")==5);

        CHECK(!checkpoint.due());
        script({{"speech_receipt_accepted","spoken"}});
        finish(false,3); // Repeated terminal callbacks schedule exactly one receipt.
        CHECK(drain(current.value())==std::vector{Stage::receipt_accepted} && receipts()==1 && heard==std::vector{current.value()});
        CHECK(checkpoint.due() && checkpoint.revision()==1);
        script({{"receipt_conflict",""}},"error"); finish(false);
        CHECK(drain(current.value())==std::vector{Stage::receipt_rejected} && receipts()==2 && heard.size()==1);
        script({}); finish(false); // Complete transport, no receipt status.
        CHECK(drain(current.value())==std::vector{Stage::receipt_rejected} && receipts()==3 && heard.size()==1);
        script({{"speech_receipt_accepted","spoken"},{"speech_receipt_accepted","spoken"}}); finish(false);
        CHECK(drain(current.value())==std::vector{Stage::receipt_rejected} && receipts()==4 && heard.size()==1);
        script({{"speech_receipt_accepted","interrupted"}}); finish(true); // Accepted, but not heard.
        CHECK(drain(current.value())==std::vector{Stage::receipt_accepted} && receipts()==5 && heard.size()==1);
        wire.empty_body=true; finish(false); // Bare HTTP 200.
        CHECK(drain(current.value())==std::vector{Stage::receipt_rejected} && receipts()==6 && heard.size()==1);
        wire.empty_body=false;
        script({{"speech_receipt_accepted","spoken"}}); script({{"speech_receipt_accepted","spoken"}});
        finish(false); finish(false); // One drain, two accepted heard receipts.
        CHECK(drain(current.value())==std::vector(2,Stage::receipt_accepted) && receipts()==8 && heard.size()==3);
        CHECK(checkpoint.revision()==3); // Rejected, interrupted and bare receipts never raised the frontier.

        // ContextPublication's checkpoint step: only an exact context_accepted saves the cutoff, and it covers only
        // the revision read before its publication.
        const auto saved_player=protocol_native::Identity{"0x00000014","Fallout4.esm",playthrough,"Sole Survivor"};
        const auto checkpoint_publish=[&](client::SaveCheckpoint& owner,std::uint64_t revision,
                                           std::vector<protocol_native::Status> statuses,std::string end="complete") {
            script(std::move(statuses),std::move(end));
            const auto outcome=synth.publish_context(0,playthrough,saved_player,std::nullopt,{},{},std::nullopt,{},{},{});
            return owner.acknowledge(synth,outcome,playthrough,revision,current,session.token());
        };
        const auto unsaved=store.for_save();
        CHECK(!checkpoint_publish(checkpoint,checkpoint.revision(),{{"context_accepted",""}},"error") && checkpoint.due());
        CHECK(!checkpoint_publish(checkpoint,checkpoint.revision(),{}) && checkpoint.due()); // Bare completion.
        CHECK(store.for_save()==unsaved); // A failed publication saves nothing and the frontier stays due.
        auto revision=checkpoint.revision();
        script({{"speech_receipt_accepted","spoken"}}); finish(false); // Heard while the publication is in flight.
        CHECK(drain(current.value())==std::vector{Stage::receipt_accepted} && heard.size()==4 && checkpoint.revision()==revision+1);
        CHECK(checkpoint_publish(checkpoint,revision,{{"context_accepted",""}}) && checkpoint.due()); // Earlier revision.
        CHECK(checkpoint_publish(checkpoint,checkpoint.revision(),{{"context_accepted",""}}) && !checkpoint.due()); // Covering.

        // A replacement binding revokes this writer: its later heard receipt and ACK leave the new binding untouched.
        const auto before_replacement=store.for_save();
        client::SaveCheckpoint replacement{&store,*store.bind(playthrough,store.lifetime()),session.token(),terminal};
        revision=checkpoint.revision();
        script({{"speech_receipt_accepted","spoken"}}); finish(false);
        CHECK(drain(current.value())==std::vector{Stage::receipt_accepted} && heard.size()==5);
        CHECK(checkpoint.revision()==revision && !checkpoint.due() && replacement.revision()==0 && !replacement.due());
        CHECK(!checkpoint_publish(checkpoint,revision,{{"context_accepted",""}}) && store.for_save()==before_replacement);
        script({}); // The old trace treated this transport-complete, status-less reply as accepted.
        const auto unacknowledged=synth.send_speech_receipt({"request","request:dialogue:1",protocol_native::Identity{"0x0001A4D7",
            "Fallout4.esm","save-001","Preston"},protocol_native::SpeechReceiptOutcome::audio_completed},{current.value(),1,{},"turn:receipts"});
        CHECK(unacknowledged.status==client::RequestStatus::complete && !client::accepted_receipt_state(unacknowledged));
        finish(false);
        CHECK(drain(current.value()+1).empty() && receipts()==11); // A replaced generation drops its receipt unsent.
        session.cancel(); finish(false);
        CHECK(drain(current.value()).empty() && receipts()==11 && heard.size()==5); // Retired session sends nothing.

        network.shutdown(tasks::ShutdownMode::cancel_pending);
    }
    {
        // Ordinary delivery receipts through the production SpeechDelivery: only a server-marked NPC line of a session that
        // negotiated dialogue.delivery_receipts gets a hook; only its exact accepted heard ACK raises the frontier and
        // settles a gated rechat parent. The reading timer, interrupted audio and refusals never do.
        runtime::FakeFalloutRuntime fallout{core::RuntimeVariant::flat};
        const auto snapshot=fallout.capture_snapshot(core::SnapshotClock::now());
        const auto current=snapshot->generation();
        ScriptedTransport wire; wire.delivery_receipts=true;
        client::SynthClient synth{wire,client::SessionOptions{.runtime_session_id="session:flat:ordinary-receipts",
            .runtime_variant="flat",.client_version="test",.runtime_version="1.10.163",
            .capabilities={"dialogue.delivery_receipts","dialogue.turn_ownership"},.protocol_version=2}};
        CHECK(synth.initialize(current.value(),false).status==client::RequestStatus::complete
            && synth.delivery_receipts_ready() && !synth.native_turn_ready());
        tasks::TaskLanes network{{tasks::LaneConfig{"network",4,1,3}},0};
        std::atomic_bool terminal{};
        core::CancellationSource session{current};
        auto trace=std::make_shared<diagnostics::ConversationTrace>();
        core::SaveContextStore store;
        CHECK(store.start_new_game([] { core::PlaythroughUuid bytes{}; bytes.fill(0x5b); return std::optional{bytes}; }).resolution==
            core::IdentityResolution::new_game);
        client::SaveCheckpoint checkpoint{&store,*store.bind(*store.playthrough_id(),store.lifetime()),session.token(),terminal};
        std::vector<std::uint64_t> heard;
        client::SpeechDelivery speech{config::Config{},{synth,network,session.token(),terminal,trace,[](std::string){},
            [&](std::uint64_t value,const core::CancellationToken& token) {
                if(!token.is_cancelled()) heard.push_back(value);
                checkpoint.note_heard_receipt(value,token);
            }}};
        const auto player=client::wire_identity(snapshot->player());
        unsigned ordinal{};
        const auto line_for=[&](protocol_native::Dialogue dialogue) {
            return protocol_native::Line{"ordinary:dialogue:"+std::to_string(++ordinal),"ordinary","turn:ordinary","flat",
                current.value(),std::move(dialogue),2,1};
        };
        const auto marked=[&](protocol_native::Speaker speaker) {
            protocol_native::Dialogue dialogue{std::move(speaker),"Line"}; dialogue.receipt_required=true; return dialogue;
        };
        const protocol_native::Identity piper{"0x00002F25","Fallout4.esm","save-001","Piper"};
        // No hook: an unmarked ordinary line, a marked line spoken by the captured player, or no response snapshot.
        const protocol_native::Dialogue plain{piper,"Line"};
        CHECK(!speech.receipt_hook(line_for(plain),plain,snapshot));
        const auto self=marked(player);
        CHECK(!speech.receipt_hook(line_for(self),self,snapshot));
        const auto a=marked(piper);
        CHECK(!speech.receipt_hook(line_for(a),a,{}));
        const auto finish=[&](presentation::DialogueDelivery terminal_state,bool cancelled,unsigned callbacks=1) {
            const auto line=line_for(a);
            core::CancellationSource owner{session.token()};
            if(cancelled) owner.cancel();
            const presentation::DialogueCaption caption{.generation=current.value(),.cancellation=owner.token(),
                .on_terminal=speech.receipt_hook(line,a,snapshot)};
            CHECK(caption.on_terminal);
            caption.mark_delivery(presentation::DialogueDelivery::playing);
            for(unsigned i=0;i<callbacks;++i) caption.mark_delivery(terminal_state);
            return line;
        };
        const auto drain=[&](std::uint64_t generation) {
            speech.pump(generation,fallout); (void)network.run_until_idle();
            std::vector<diagnostics::ConversationStage> stages;
            while(const auto record=trace->take()) stages.push_back(record->stage);
            return stages;
        };
        const auto script=[&](std::vector<protocol_native::Status> statuses,std::string end="complete") {
            wire.statuses.push_back(std::move(statuses)); wire.ends.push_back(std::move(end));
        };
        using Stage=diagnostics::ConversationStage;
        using Delivery=presentation::DialogueDelivery;
        const auto receipts=[&] { return std::ranges::count(wire.types,"speech_receipt"); };
        // Receipts bind to an acknowledged context of this generation, as on a live session.
        script({{"context_accepted",""}});
        CHECK(synth.context_accepted(synth.publish_context(0,"save-001",player,std::nullopt,{},{},std::nullopt,{},{},{})));
        script({{"speech_receipt_accepted","spoken"}});
        const auto first=finish(Delivery::spoken,false,3); // A: completed audio, repeated terminal callbacks.
        CHECK(!speech.receipt_settled(current.value(),first.request_id,first.line_id)); // Not settled before the exchange.
        CHECK(drain(current.value())==std::vector{Stage::receipt_accepted} && receipts()==1 && heard==std::vector{current.value()});
        CHECK(checkpoint.revision()==1 && speech.receipt_settled(current.value(),first.request_id,first.line_id)==true);
        CHECK(!speech.receipt_settled(current.value()+1,first.request_id,first.line_id));
        script({{"speech_receipt_accepted","interrupted"}});
        const auto second=finish(Delivery::spoken,true); // B: interrupted mid-line.
        CHECK(drain(current.value())==std::vector{Stage::receipt_accepted} && receipts()==2 && heard.size()==1);
        CHECK(checkpoint.revision()==1 && speech.receipt_settled(current.value(),second.request_id,second.line_id)==false);
        script({{"receipt_owner_mismatch",""}},"error");
        const auto refused=finish(Delivery::spoken,false);
        CHECK(drain(current.value())==std::vector{Stage::receipt_rejected} && heard.size()==1
            && speech.receipt_settled(current.value(),refused.request_id,refused.line_id)==false);
        const auto reading=finish(Delivery::text_complete,false); // The reading timer is not a renderer ACK.
        CHECK(drain(current.value()).empty() && receipts()==3 && !speech.receipt_settled(current.value(),reading.request_id,reading.line_id));
        (void)finish(Delivery::spoken,false);
        CHECK(drain(current.value()+1).empty() && receipts()==3 && heard.size()==1); // A replaced generation sends nothing.

        // Possible player input history: enrolled replies raise no emission frontier and none is heard here, so the exact
        // input outcome (PluginSession's DialogueRequests sink) raises it, once per request, under the session token. The
        // server may store the input before a failed or cancelled response completes, so every dispatched outcome, even
        // without a reply, may be history. This conservative dirtiness proves no acceptance or delivery.
        const auto playthrough=*store.playthrough_id();
        const auto saved_player=protocol_native::Identity{"0x00000014","Fallout4.esm",playthrough,"Sole Survivor"};
        const auto covering=[&](client::SaveCheckpoint& owner) {
            const auto revision=owner.revision();
            script({{"context_accepted",""}});
            return owner.acknowledge(synth,synth.publish_context(0,playthrough,saved_player,std::nullopt,{},{},std::nullopt,{},{},{}),
                                     playthrough,revision,current,session.token());
        };
        CHECK(covering(checkpoint) && !checkpoint.due());
        const auto input=[&](bool reply,std::vector<protocol_native::Status> statuses,std::string end,
                             const core::CancellationToken& turn) {
            script({{"context_accepted",""}});
            auto binding=synth.publish_context(0,playthrough,saved_player,std::nullopt,{},{},std::nullopt,{},{},{}).context_binding;
            binding.cancellation=turn;
            script(std::move(statuses),std::move(end)); wire.reply=reply;
            auto outcome=synth.send_text("Hello",{},binding);
            wire.reply=false;
            if(const auto possible=client::possible_input_history_generation(outcome))
                checkpoint.note_possible_input_history(*possible,session.token());
            return outcome;
        };
        // Each simulated dispatched outcome without any dialogue line is due, and the next exact context ACK covers it.
        const auto due_once=[&](client::RequestStatus status,const client::RequestOutcome& outcome,std::uint64_t before) {
            CHECK(outcome.status==status && std::ranges::none_of(outcome.lines,[](const auto& line) {
                return std::holds_alternative<protocol_native::Dialogue>(line.payload); }));
            CHECK(checkpoint.revision()==before+1 && checkpoint.due() && receipts()==3 && heard.size()==1);
            CHECK(covering(checkpoint) && !checkpoint.due());
        };
        core::CancellationSource turn{session.token()};
        auto revision=checkpoint.revision();
        // Unrecognized speech is conservatively due too; it is not called accepted.
        due_once(client::RequestStatus::complete,input(false,{{"speech_not_recognized",""}},"complete",turn.token()),revision++);
        due_once(client::RequestStatus::server_failure,input(false,{},"error",turn.token()),revision++); // Provider error.
        due_once(client::RequestStatus::cancelled,input(false,{},"cancelled",turn.token()),revision++); // Server cancel.
        wire.timeout=true; const auto lost=input(false,{},"complete",turn.token());
        wire.timeout=false; wire.statuses.clear(); wire.ends.clear(); // The timed-out request consumed no script.
        due_once(client::RequestStatus::transport_failure,lost,revision++);
        script({{"context_accepted",""}});
        auto bare=synth.publish_context(0,playthrough,saved_player,std::nullopt,{},{},std::nullopt,{},{},{}).context_binding;
        wire.empty_body=true; auto malformed=synth.send_text("Hello",{},bare); wire.empty_body=false;
        if(const auto possible=client::possible_input_history_generation(malformed))
            checkpoint.note_possible_input_history(*possible,session.token());
        due_once(client::RequestStatus::malformed_response,malformed,revision++);
        {   // The player cancels after dispatch and before the first reply line.
            core::CancellationSource inflight{session.token()};
            wire.dispatched=[&] { inflight.cancel(); };
            due_once(client::RequestStatus::cancelled,input(true,{},"complete",inflight.token()),revision++);
            wire.dispatched={};
        }
        // A complete input with its enrolled, unheard reply and no player echo makes the publication due exactly once.
        CHECK(input(true,{},"complete",turn.token()).status==client::RequestStatus::complete);
        CHECK(checkpoint.revision()==++revision && checkpoint.due() && receipts()==3 && heard.size()==1);
        CHECK(covering(checkpoint) && !checkpoint.due());
        // A later heard receipt after that ACK raises the frontier again.
        script({{"speech_receipt_accepted","spoken"}}); (void)finish(Delivery::spoken,false);
        CHECK(drain(current.value())==std::vector{Stage::receipt_accepted} && heard.size()==2 && checkpoint.due());
        CHECK(covering(checkpoint) && !checkpoint.due());
        // A pre-cancelled turn is never sent, so it claims nothing.
        turn.cancel(); revision=checkpoint.revision();
        const auto unsent=input(true,{},"complete",turn.token());
        CHECK(unsent.status==client::RequestStatus::cancelled && unsent.detail==client::request_cancelled_before_send
            && !client::possible_input_history_generation(unsent) && checkpoint.revision()==revision);
        CHECK(wire.statuses.size()==1); wire.statuses.clear(); wire.ends.clear(); // Its unsent script.
        // A stale generation, then a retired writer, leave the frontier and the newer binding untouched.
        checkpoint.note_possible_input_history(current.value()+1,session.token());
        CHECK(checkpoint.revision()==revision && !checkpoint.due());
        client::SaveCheckpoint replacement{&store,*store.bind(playthrough,store.lifetime()),session.token(),terminal};
        core::CancellationSource later{session.token()};
        CHECK(input(false,{},"error",later.token()).status==client::RequestStatus::server_failure);
        CHECK(checkpoint.revision()==revision && !checkpoint.due() && replacement.revision()==0 && !replacement.due());
        network.shutdown(tasks::ShutdownMode::cancel_pending);
    }
    { // music.performance.v1: full-duration WAV playback (no trim), fail-closed audio failure, no rechat overlap cut, ducking & live safety interrupt.
        fake_xaudio::reset();
        core::CancellationSource cancellation{generation};
        audio::NativeAudioPlayback playback;
        const audio::SpeechOwnerPump owner = [](const auto&, bool) { return true; };

        // Full-duration playback: even with non-zero skip_begin_ms/skip_end_ms, music_song plays full PlayBegin=0, PlayLength=total_samples.
        auto song = clip(cancellation.token(), "song-full");
        song.music_song = true;
        song.skip_begin_ms = 500;
        song.skip_end_ms = 500;
        auto song_caption = std::make_shared<const presentation::DialogueCaption>(presentation::DialogueCaption{
            .generation = generation.value(), .speaker = "Magnolia", .text = "Goodneighbor Blues",
            .cancellation = cancellation.token(), .request_id = "request", .line_id = "song-1",
            .context_sequence = 3, .music_song = true});
        song.caption = song_caption;
        CHECK(playback.enqueue(song));
        CHECK(pump_until(playback, generation.value(), owner, true));
        CHECK(fake_xaudio::last_play_begin == 0U && fake_xaudio::last_play_length == 16U);
        CHECK(playback.playing_music_song(generation.value()));
        CHECK(playback.active_music_song_speaker(generation.value()) == std::optional<std::uint32_t>{0x101U});

        // No speculative rechat overlap cut while a song is playing.
        audio::NativeAudioPlayback rechat_lane;
        auto rechat_clip = clip(cancellation.token(), "rechat-child");
        rechat_clip.request_id = "request-child";
        rechat_clip.speaker_id = "0x00000102";
        rechat_clip.speech_owner->speaker.form_id = 0x102U;
        rechat_clip.timed_parent = song_caption;
        CHECK(playback.enqueue(rechat_clip));
        playback.offer_rechat(rechat_lane, generation.value());
        CHECK(rechat_lane.idle());

        // Live continuity interruption halts active song and marks caption discarded (never spoken/text_complete).
        playback.interrupt_music_song(generation.value());
        CHECK(!playback.playing_music_song(generation.value()));
        CHECK(song_caption->delivery->load() == presentation::DialogueDelivery::discarded);
        CHECK(playback.stop_on_game_thread(owner));
    }
    { // music.performance.v1: fail-closed on audio failure (never downgrades music_song to text-only fallback).
        fake_xaudio::reset();
        fake_xaudio::fail_create = true;
        core::CancellationSource cancellation{generation};
        audio::NativeAudioPlayback playback;
        const audio::SpeechOwnerPump owner = [](const auto&, bool) { return true; };
        auto song = clip(cancellation.token(), "song-fail");
        song.music_song = true;
        auto song_caption = std::make_shared<const presentation::DialogueCaption>(presentation::DialogueCaption{
            .generation = generation.value(), .speaker = "Magnolia", .text = "Never silent subtitles",
            .cancellation = cancellation.token(), .request_id = "request", .line_id = "song-fail-1",
            .context_sequence = 3, .music_song = true});
        song.caption = song_caption;
        CHECK(playback.enqueue(song));
        presentation::DialogueCaptions::Caption failed_caption;
        for (unsigned i = 0; i < 100000 && !playback.idle(); ++i) {
            (void)playback.pump(generation.value(), owner, &failed_caption);
            std::this_thread::yield();
        }
        CHECK(playback.idle());
        CHECK(!failed_caption);
        CHECK(song_caption->delivery->load() == presentation::DialogueDelivery::discarded);
    }
    { // music.performance.v1: SpeechDelivery::pump ducks BGM unconditionally during song, respects menu pause, and interrupts on combat/cell-change/unload.
        fake_xaudio::reset();
        core::CancellationSource session_src{generation};
        std::atomic_bool terminal{false};
        ScriptedTransport wire;
        client::SynthClient synth_client{wire, {
            .runtime_session_id = "session:song-delivery", .runtime_variant = "flat",
            .client_version = "0.1.0", .runtime_version = "1.11.240",
            .capabilities = {"dialogue.text", "dialogue.audio", "music.performance.v1"},
            .protocol_version = 2}};
        CHECK(synth_client.initialize(generation.value(), "en-US").status == client::RequestStatus::complete);
        tasks::TaskLanes network{{{"network", 4, 1, 1}}, 1};
        config::Config cfg;
        cfg.audio.duck_music = false; // Song playback must duck BGM even when regular speech ducking is disabled.
        cfg.audio.spatial_playback = false;
        cfg.audio.pre_clip_ms = 250;
        cfg.audio.post_clip_ms = 250;
        auto trace = std::make_shared<diagnostics::ConversationTrace>();
        client::SpeechDelivery delivery{cfg, {synth_client, network, session_src.token(), terminal, trace, [](std::string) {}}};
        runtime::FakeFalloutRuntime rt{core::RuntimeVariant::flat};
        // Failed speech on music_song must fail closed (discarded, never enqueued to text captions).
        protocol_native::Line failed_line{"song-failed", "req-s-1", "turn-s-1", "flat", generation.value(), protocol_native::Start{}, 2, 1};
        protocol_native::Dialogue failed_dlg{protocol_native::Identity{"0x00000101", "Fallout4.esm", "save:a", "Magnolia"},
            "Broken track", std::nullopt,
            protocol_native::Speech{"utt-bad", "0123456789abcdef0123456789abcdef", "failed", 30000, std::nullopt}};
        failed_dlg.music_song = true;
        failed_line.payload = failed_dlg;
        client::ConversationHolds holds;
        const auto snapshot = rt.capture_snapshot(core::SnapshotClock::now());
        auto bad_cap = delivery.make_caption(failed_line, failed_dlg, session_src.token(), snapshot, false, holds);
        delivery.deliver(failed_line, failed_dlg, snapshot, session_src.token(), bad_cap);
        CHECK(delivery.captions_idle());
        CHECK(bad_cap->delivery->load() == presentation::DialogueDelivery::discarded);
        // Live song playback through SpeechDelivery: ducks BGM, respects menu pause, and halts cleanly on can_continue_performance=false.
        auto song_bytes = wave(1);
        // Make one non-zero sample so wave_is_silent returns false.
        auto non_silent = std::make_shared<std::vector<std::byte>>(*song_bytes);
        (*non_silent)[44] = std::byte{0x40};
        const auto song_sha = media_fetch::sha256_hex(*non_silent);
        struct SongMediaTransport final : client::IHttpTransport {
            std::string body;
            client::HttpResult send(const client::HttpRequest& req, const client::Cancelled&) override {
                if (req.method == client::HttpMethod::get && req.target.starts_with("/media.php/"))
                    return {client::TransportFailure::none, {200, "audio/wav", body}};
                const auto ev = json::parse(req.body);
                const auto mk = [&](std::string t, json::Value pl) {
                    return json::write(json::Value{protocol_native::object({
                        {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                        {"type", std::move(t)}, {"line_id", "l-" + std::to_string(rand())},
                        {"request_id", protocol_native::text(ev, "request_id")}, {"turn_id", protocol_native::text(ev, "turn_id")},
                        {"generation", protocol_native::integer(ev, "generation")}, {"game", "fo4"},
                        {"runtime_variant", protocol_native::text(ev, "runtime_variant")},
                        {"context_sequence", protocol_native::integer(ev, "context_sequence")},
                        {"payload", std::move(pl)}})}) + "\n";
                };
                std::string resp = mk("response_start", json::Value{protocol_native::object({{"server_version", "test"}})});
                resp += mk("status", json::Value{protocol_native::object({{"code", "init_accepted"}, {"music_performance", true}})});
                resp += mk("response_end", json::Value{protocol_native::object({{"status", "complete"}})});
                return {client::TransportFailure::none, {200, "application/x-ndjson", std::move(resp)}};
            }
            void cancel_all() noexcept override {}
        } media_wire;
        media_wire.body.assign(reinterpret_cast<const char*>(non_silent->data()), non_silent->size());
        client::SynthClient media_client{media_wire, {
            .runtime_session_id = "session:song-live", .runtime_variant = "flat",
            .client_version = "0.1.0", .runtime_version = "1.11.240",
            .capabilities = {"dialogue.text", "dialogue.audio", "music.performance.v1"},
            .protocol_version = 2}};
        CHECK(media_client.initialize(generation.value(), "en-US").status == client::RequestStatus::complete);
        client::SpeechDelivery live_delivery{cfg, {media_client, network, session_src.token(), terminal, trace, [](std::string) {}}};
        rt.set_speech_owner_admitted(true);
        rt.set_actors({core::ActorSnapshot{0x101, "Magnolia", {10.0, 0.0, 0.0}, "Fallout4.esm", "fake-playthrough"}});
        const auto live_snap = rt.capture_snapshot(core::SnapshotClock::now());
        protocol_native::Line song_line{"song-live-1", "req-live-1", "turn-live-1", "flat", generation.value(), protocol_native::Start{}, 2, 1};
        protocol_native::Dialogue song_dlg{protocol_native::Identity{"0x00000101", "Fallout4.esm", "fake-playthrough", "Magnolia"},
            "Goodneighbor Rain", std::nullopt,
            protocol_native::Speech{"utt-live-song", "0123456789abcdef0123456789abcdef", "ready", 60000,
                protocol_native::Media{"media/" + song_sha, "audio/wav", song_sha, static_cast<std::uint64_t>(non_silent->size())}}};
        song_dlg.music_song = true;
        song_line.payload = song_dlg;
        auto live_cap = live_delivery.make_caption(song_line, song_dlg, session_src.token(), live_snap, false, holds);
        live_cap->admission->accept(core::SnapshotClock::now());
        live_delivery.deliver(song_line, song_dlg, live_snap, session_src.token(), live_cap);
        for (unsigned i = 0; i < 200000 && !live_delivery.playback_frame(); ++i) {
            live_delivery.pump(generation.value(), rt, false);
            std::this_thread::yield();
        }
        CHECK(live_delivery.playback_frame().has_value());
        CHECK(fake_xaudio::last_play_begin == 0U && fake_xaudio::last_play_length == 16U);
        CHECK(rt.music_ducked()); // Song playback ducks BGM even when cfg.audio.duck_music == false.

        // Menu pause is respected cleanly (does not falsely interrupt the song while menu is open).
        rt.set_can_continue_performance(0x101, false);
        live_delivery.set_paused(true);
        live_delivery.pump(generation.value(), rt, true);
        CHECK(!live_delivery.playback_idle());

        // Resuming from menu with can_continue_performance == false (combat/death/cell-change/unload) immediately halts song and releases duck.
        live_delivery.set_paused(false);
        live_delivery.pump(generation.value(), rt, false);
        CHECK(live_delivery.playback_idle());
        CHECK(live_cap->delivery->load() == presentation::DialogueDelivery::discarded);
        CHECK(!rt.music_ducked());
        CHECK(live_delivery.captions_idle()); // Never fell back to text-only subtitles.
        CHECK(live_delivery.stop_on_game_thread(rt, false));
        CHECK(delivery.stop_on_game_thread(rt, false));
        network.shutdown(tasks::ShutdownMode::cancel_pending);
    }
    // P0-3: Dropping/stashing a carried Talking Object while menu-paused must stop BOTH its paused active clip
    // and any queued clips for that speaker without stopping unrelated speakers, and must not resume after unpausing.
    {
        fake_xaudio::reset();
        core::CancellationSource cancellation{generation};
        audio::NativeAudioPlayback playback;
        const auto owner_pump = [](const std::optional<runtime::RuntimeSpeechOwner>&, bool) { return true; };

        auto obj_active = clip(cancellation.token(), "obj-1");
        obj_active.speaker_id = "0x0001F25D";
        obj_active.speech_owner->speaker.form_id = 0x0001F25D;
        obj_active.speech_owner->object_speaker = true;
        obj_active.speech_owner->object_carried = true;
        obj_active.caption = std::make_shared<const presentation::DialogueCaption>(presentation::DialogueCaption{
            .generation = generation.value(), .speaker = "Skully", .text = "First line",
            .cancellation = cancellation.token(), .request_id = "request", .line_id = "obj-1"});

        auto obj_queued = clip(cancellation.token(), "obj-2");
        obj_queued.speaker_id = "0x0001F25D";
        obj_queued.speech_owner->speaker.form_id = 0x0001F25D;
        obj_queued.speech_owner->object_speaker = true;
        obj_queued.caption = std::make_shared<const presentation::DialogueCaption>(presentation::DialogueCaption{
            .generation = generation.value(), .speaker = "Skully", .text = "Second line",
            .cancellation = cancellation.token(), .request_id = "request", .line_id = "obj-2"});

        auto other_queued = clip(cancellation.token(), "npc-1");
        other_queued.speaker_id = "0x00002F25";
        other_queued.speech_owner->speaker.form_id = 0x00002F25;

        CHECK(playback.enqueue(obj_active));
        CHECK(playback.enqueue(obj_queued));
        CHECK(playback.enqueue(other_queued));
        CHECK(pump_until(playback, generation.value(), owner_pump, true));
        CHECK(playback.active_frame().has_value());
        CHECK(playback.active_frame()->speaker_id == "0x0001F25D");

        // Open Pip-Boy / ContainerMenu: playback pauses, so active_frame() returns nullopt.
        playback.set_paused(true);
        CHECK(!playback.active_frame().has_value());
        CHECK(!playback.idle());

        // Drop/stash the carried Item NPC while paused: stop_speaker must stop active + queued for 0x0001F25D.
        CHECK(playback.stop_speaker("0x0001F25D"));
        CHECK(obj_queued.caption->delivery->load() == presentation::DialogueDelivery::discarded);
        CHECK(!playback.stop_speaker("0x0001F25D")); // Nothing left for that speaker.

        // Close menu and resume: the dropped object must NOT resume, while the unrelated NPC queued clip plays next.
        playback.set_paused(false);
        CHECK(pump_until(playback, generation.value(), owner_pump, true));
        CHECK(playback.active_frame().has_value());
        CHECK(playback.active_frame()->speaker_id == "0x00002F25");

        CHECK(playback.stop_on_game_thread(owner_pump, true));
    }
    // P0-3 via SpeechDelivery::stop_object_speaker while menu-paused.
    {
        fake_xaudio::reset();
        core::CancellationSource session_src{generation};
        std::atomic_bool terminal{};
        auto trace = std::make_shared<diagnostics::ConversationTrace>();
        tasks::TaskLanes network{{{"network", 4, 1, 1}}, 1};
        config::Config cfg;
        cfg.audio.spatial_playback = false;
        cfg.audio.voice_volume_percent = 100;
        cfg.audio.pre_clip_ms = 0;
        cfg.audio.post_clip_ms = 0;
        runtime::FakeFalloutRuntime rt{core::RuntimeVariant::flat};
        rt.set_speech_owner_admitted(true);
        client::ConversationHolds holds;

        auto raw_wav = wave();
        auto wav_bytes = std::make_shared<std::vector<std::byte>>(*raw_wav);
        (*wav_bytes)[44] = std::byte{0x40};
        const auto sha = media_fetch::sha256_hex(*wav_bytes);
        struct ObjMediaWire final : client::IHttpTransport {
            std::string body;
            client::HttpResult send(const client::HttpRequest& request, const client::Cancelled&) override {
                if (request.method == client::HttpMethod::get && request.target.starts_with("/media.php/"))
                    return {client::TransportFailure::none, {200, "audio/wav", body}};
                const auto ev = json::parse(request.body);
                const auto mk = [&](std::string type, json::Value payload) {
                    return json::write(json::Value{protocol_native::object({
                        {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                        {"type", type}, {"line_id", type},
                        {"request_id", protocol_native::text(ev, "request_id")},
                        {"turn_id", protocol_native::text(ev, "turn_id")},
                        {"generation", protocol_native::integer(ev, "generation")},
                        {"game", "fo4"}, {"runtime_variant", "flat"},
                        {"payload", std::move(payload)}, {"context_sequence", std::uint64_t{0}}
                    })}) + "\n";
                };
                return {client::TransportFailure::none, {200, "application/x-ndjson",
                    mk("response_start", json::Value{protocol_native::object({{"server_version", "test"}})}) +
                    mk("status", json::Value{protocol_native::object({{"code", "init_accepted"}, {"object_npcs", true}})}) +
                    mk("response_end", json::Value{protocol_native::object({{"status", "complete"}})})}};
            }
            void cancel_all() noexcept override {}
        } wire;
        wire.body.assign(reinterpret_cast<const char*>(wav_bytes->data()), wav_bytes->size());
        client::SynthClient media_client{wire, {
            .runtime_session_id = "session:obj-pause", .runtime_variant = "flat",
            .client_version = "1.0.0", .runtime_version = "1.11.240",
            .capabilities = {"dialogue.text", "dialogue.audio", "npc.object.v1"},
            .protocol_version = 2}};
        CHECK(media_client.initialize(generation.value(), "en-US").status == client::RequestStatus::complete);
        client::SpeechDelivery delivery{cfg, {media_client, network, session_src.token(), terminal, trace, [](std::string) {}}};
        delivery.set_object_speaker_resolver(
            [](const core::RuntimeSnapshot&, const protocol_native::Identity& id)
                -> std::optional<client::SpeechDelivery::ObjectSpeakerLocation> {
                if (id.form_id == "0x0001F25D") {
                    return client::SpeechDelivery::ObjectSpeakerLocation{0x0001F25D, 0, {0.0, 0.0, 0.0}, true, true};
                }
                return std::nullopt;
            });
        rt.set_actors({});
        const auto snap = rt.capture_snapshot(core::SnapshotClock::now());
        protocol_native::Line obj_line{"obj-line-1", "req-obj-1", "turn-obj-1", "flat", generation.value(), protocol_native::Start{}, 2, 1};
        protocol_native::Dialogue obj_dlg{
            protocol_native::Identity{"0x0001F25D", "Fallout4.esm", "fake-playthrough", "Skully"},
            "Hey, don't drop me!", std::nullopt,
            protocol_native::Speech{"utt-obj-1", "0123456789abcdef0123456789abcdef", "ready", 5000,
                protocol_native::Media{"media/" + sha, "audio/wav", sha, static_cast<std::uint64_t>(wav_bytes->size())}}};
        obj_line.payload = obj_dlg;
        auto obj_cap = delivery.make_caption(obj_line, obj_dlg, session_src.token(), snap, false, holds);
        obj_cap->admission->accept(core::SnapshotClock::now());
        delivery.deliver(obj_line, obj_dlg, snap, session_src.token(), obj_cap);
        for (unsigned i = 0; i < 200000 && !delivery.playback_frame(); ++i) {
            delivery.pump(generation.value(), rt, false);
            std::this_thread::yield();
        }
        CHECK(delivery.playback_frame().has_value());
        CHECK(delivery.playback_frame()->speaker_id == "0x0001F25D");

        // Pause playback (Pip-Boy / ContainerMenu open), then drop the Talking Object.
        delivery.set_paused(true);
        delivery.pump(generation.value(), rt, true);
        CHECK(!delivery.playback_frame().has_value());
        CHECK(!delivery.playback_idle());

        delivery.stop_object_speaker(0x0001F25D);
        CHECK(delivery.playback_idle());

        // Resuming from menu must remain silent/idle.
        delivery.set_paused(false);
        delivery.pump(generation.value(), rt, false);
        CHECK(delivery.playback_idle());
        CHECK(!delivery.playback_frame().has_value());

        CHECK(delivery.stop_on_game_thread(rt, false));
        network.shutdown(tasks::ShutdownMode::cancel_pending);
    }
    std::cout<<"native playback tests passed: deferred spatial start/resume, sample preservation, text timeout/failure fallback, destination-major channel mixing, heard receipt ACKs and lifecycle fences\n";
} catch(const std::exception& error) { std::cerr<<error.what()<<'\n'; return 1; }
