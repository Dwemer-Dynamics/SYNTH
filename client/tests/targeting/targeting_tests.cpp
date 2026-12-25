#include "targeting/targeting.hpp"
#include "client/ambient_exchange.hpp"
#include "client/automatic_activation.hpp"
#include "core/automatic_diary_queue.hpp"
#include "core/picked_reference_mailbox.hpp"
#include "core/talking_object.hpp"
#include "integration/external_requests.hpp"

#include <chrono>
#include <iostream>
#include <stdexcept>
#include <string>
#include <vector>

namespace {
using namespace std::chrono_literals;
int checks{};
#define CHECK(x) do { ++checks; if (!(x)) throw std::runtime_error{std::string{"check failed: "} + #x}; } while (false)

synth::core::WorldPose pose(synth::core::Vec3 position, synth::core::Vec3 forward = {1, 0, 0}) {
    return {position, synth::core::UnitVector3::from(forward), synth::core::UnitVector3::from({0, 0, 1})};
}

synth::core::ActorSnapshot actor_with_state(std::string life_state, std::string posture) {
    return synth::core::ActorSnapshot{
        0x1234, "Piper", {}, "Fallout4.esm", "save-a", true, false, false, false,
        false, 1, "HumanRace", "female", "FemaleBoston", false, 100.0, 100.0, {},
        std::nullopt, {}, "effective", std::move(life_state), std::move(posture)};
}

struct AmbientState {
    bool alive{true}, disabled{}, combat{}, hostile{}, talking{}, area{true};
    std::string race{"HumanRace"}, life{"alive"}, posture{"normal"}, save{"save-a"}, plugin{"Fallout4.esm"};
    std::optional<bool> sight;
};

synth::core::ActorSnapshot ambient_actor(std::uint32_t id, synth::core::Vec3 position, AmbientState state = {}) {
    return {id,"Same display name",position,state.plugin,state.save,state.alive,state.disabled,state.combat,state.hostile,
        false,1,state.race,"male","Voice",false,100,100,{},state.sight,{},"unavailable",state.life,state.posture,
        false,0,false,state.talking,false,{},id,"Fallout4.esm","unavailable","unavailable",true,true,state.area};
}

synth::core::RuntimeSnapshot ambient_scene(std::vector<synth::core::ActorSnapshot> actors,
    synth::core::SnapshotClock::time_point now, synth::core::RuntimeVariant lane = synth::core::RuntimeVariant::flat,
    std::optional<synth::core::TimedPose> hmd = {}, bool player_combat = false) {
    using namespace synth::core;
    return {Game::fallout4,lane,RuntimeGeneration::initial(),4,now,pose({}),std::move(hmd),{},{},
        ActorSnapshot{0x14,"Player",{},"Fallout4.esm","save-a",true,false,player_combat},std::move(actors)};
}

synth::core::RuntimeSnapshot snapshot(synth::core::RuntimeVariant variant,
                                      synth::core::SnapshotClock::time_point now,
                                      std::optional<synth::core::TimedPose> hmd = std::nullopt) {
    using namespace synth::core;
    std::vector<ActorSnapshot> actors;
    actors.emplace_back(2, "side", Vec3{5, 2, 0}, "Actors.esm", "save-a");
    actors.emplace_back(1, "center", Vec3{10, 0.25, 0}, "Actors.esm", "save-a");
    actors.emplace_back(3, "near", Vec3{2, 5, 0}, "Actors.esm", "save-a");
    return RuntimeSnapshot{Game::fallout4, variant, RuntimeGeneration::initial(), 4, now, pose({}),
                           std::move(hmd),
                           std::nullopt,
                           std::nullopt,
                           ActorSnapshot{0x14, "Sole Survivor", {}, "Fallout4.esm", "save-a"},
                           std::move(actors)};
}
}

int main() {
    try {
        using namespace synth;
        {
            const auto at=core::SnapshotClock::now();
            const auto live_generation=core::RuntimeGeneration::initial();
            const auto distant=ambient_actor(0x91,{2000,0,0}),close=ambient_actor(0x92,{500,0,0});
            const auto scene=ambient_scene({distant,close},at).with_picked_actor(distant);
            // Existing manual bounds still pick the far actor. Automatic input
            // must apply its smaller radius before accepting the picked path.
            CHECK(targeting::select_flat_crosshair(scene,context::PlaythroughIdentity{"save-a"}).target->identity().form().form_id()==0x91);
            const auto automatic=client::select_flat_automatic_activation(scene,at,live_generation,784);
            CHECK(automatic.target&&automatic.target->identity().form().form_id()==0x92);
            CHECK(automatic.target->generation()==live_generation);
            const auto nearby_pick=ambient_actor(0x93,{700,0,0});
            CHECK(client::select_flat_automatic_activation(ambient_scene({nearby_pick,close},at).with_picked_actor(nearby_pick),at,live_generation,784)
                .target->identity().form().form_id()==0x93);
            AmbientState other_area;other_area.area=false;
            CHECK(!client::select_flat_automatic_activation(ambient_scene({ambient_actor(0x94,{1,0,0},other_area)},at),at,live_generation,784).target);
            CHECK(!client::select_flat_automatic_activation(scene,at+2001ms,live_generation,784).target);
            CHECK(!client::select_flat_automatic_activation(scene,at-1ms,live_generation,784).target);
            CHECK(!client::select_flat_automatic_activation(scene,at,core::RuntimeGeneration::from_value(2),784).target);
            CHECK(!client::select_flat_automatic_activation(scene,at,live_generation,0).target);
            CHECK(!client::select_flat_automatic_activation(scene,at,live_generation,784,[](const auto&){return false;}).target);
            CHECK(!client::select_flat_automatic_activation(ambient_scene({close},at,core::RuntimeVariant::vr),at,live_generation,784).target);
            AmbientState another_save;another_save.save="other-save";
            CHECK(client::select_flat_automatic_activation(ambient_scene({ambient_actor(0x95,{1,0,0},another_save)},at),at,live_generation,784)
                .status==targeting::TargetingStatus::identity_mismatch);
            client::AutomaticActivationCadence cadence;
            CHECK(cadence.due("save|Actors.esm|A",at));
            cadence.admitted("save|Actors.esm|A",at);
            CHECK(!cadence.due("save|Actors.esm|A",at+59s));
            // Manual deactivation filter excludes deactivated actors from automatic activation and ambient pairs
            // while leaving direct crosshair targeting reachable for wheel open and manual reactivation.
            {
                const auto deactivated = ambient_actor(0xA1, {120, 0, 0});
                const auto active_one = ambient_actor(0xA2, {200, 10, 0});
                const auto active_two = ambient_actor(0xA3, {220, -10, 0});
                const auto scene_deact = ambient_scene({deactivated, active_one, active_two}, at).with_picked_actor(deactivated);
                const auto not_deactivated = [&](const core::ActorSnapshot& a) { return a.form_id() != 0xA1; };
                // Direct crosshair still reaches the deactivated actor when permitted.
                const auto direct = targeting::select_flat_crosshair(scene_deact, context::PlaythroughIdentity{"save-a"});
                CHECK(direct.target && direct.target->identity().form().form_id() == 0xA1);
                // Automatic activation skips the deactivated crosshair actor and picks the active actor.
                const auto auto_pick = client::select_flat_automatic_activation(scene_deact, at, live_generation, 784, not_deactivated);
                CHECK(auto_pick.target && auto_pick.target->identity().form().form_id() == 0xA2);
                // Ambient pair excludes the deactivated actor and pairs only active actors.
                const auto pair = client::select_ambient_pair(scene_deact, at, live_generation, 1500, 784, not_deactivated);
                CHECK(pair && pair->speaker->form_id() == 0xA2 && pair->listener->form_id() == 0xA3);
                // With only one active actor left alongside a deactivated one, no ambient pair forms.
                const auto pair_none = client::select_ambient_pair(ambient_scene({deactivated, active_one}, at), at, live_generation, 1500, 784, not_deactivated);
                CHECK(!pair_none.has_value());
            }
            CHECK(cadence.due("save|Actors.esm|A",at+60s)); // A policy-suppressed greeting can be reconsidered.
            CHECK(cadence.due("save|Actors.esm|B",at));
            cadence.admitted("save|Actors.esm|B",at);
            cadence.forget("save|Actors.esm|A");CHECK(cadence.due("save|Actors.esm|A",at));
            CHECK(!cadence.due("save|Actors.esm|B",at));
            CHECK(!cadence.due("",at));CHECK(!cadence.due(std::string(513,'x'),at));
            cadence.clear();CHECK(cadence.due("save|Actors.esm|B",at));
            for(std::size_t index=0;index<client::AutomaticActivationCadence::capacity+20;++index)
                cadence.admitted("actor:"+std::to_string(index),at+std::chrono::seconds{static_cast<std::chrono::seconds::rep>(index)});
            CHECK(cadence.size()==client::AutomaticActivationCadence::capacity);
            CHECK(!cadence.due("actor:147",at+147s));
        }
        {
            const auto now = core::SnapshotClock::now();
            const auto generation = core::RuntimeGeneration::initial();
            AmbientState handy; handy.race="HandyRace";
            const auto first=ambient_actor(0x15,{200,0,0},handy), second=ambient_actor(0x16,{300,0,0});
            const auto scene=ambient_scene({second,first},now);
            const auto pair=client::select_ambient_pair(scene,now,generation,1750,784);
            CHECK(pair && pair->speaker->form_id()==0x15 && pair->listener->form_id()==0x16);
            CHECK(client::select_ambient_pair(ambient_scene({first,second},now),now,generation,1750,784)->speaker->form_id()==0x15);
            CHECK(!client::select_ambient_pair(ambient_scene({first},now),now,generation,1750,784));
            CHECK(!client::select_ambient_pair(scene,now-1ms,generation,1750,784));
            CHECK(!client::select_ambient_pair(scene,now+2001ms,generation,1750,784));
            CHECK(!client::select_ambient_pair(scene,now,core::RuntimeGeneration::from_value(2),1750,784));
            CHECK(!client::select_ambient_pair(scene,now,generation,0,784));
            CHECK(!client::select_ambient_pair(scene,now,generation,1750,0));
            CHECK(!client::select_ambient_pair(ambient_scene({first,second},now,core::RuntimeVariant::flat,{},true),now,generation,1750,784));
            CHECK(!client::select_ambient_pair(ambient_scene({first,first,second},now),now,generation,1750,784));
            CHECK(!client::select_ambient_pair(scene,now,generation,1750,784,[](const auto& actor){return actor.form_id()!=0x16;}));
            for (int fault=0; fault<12; ++fault) {
                AmbientState state;
                if (fault==0) state.alive=false;
                if (fault==1) state.disabled=true;
                if (fault==2) state.combat=true;
                if (fault==3) state.hostile=true;
                if (fault==4) state.talking=true;
                if (fault==5) state.area=false;
                if (fault==6) state.race="DeathclawRace";
                if (fault==7) state.life="unknown";
                if (fault==8) state.posture="sleeping";
                if (fault==9) state.sight=false;
                if (fault==10) state.save="other-save";
                if (fault==11) state.life="restrained";
                CHECK(!client::select_ambient_pair(ambient_scene({first,ambient_actor(0x16,{300,0,0},state)},now),now,generation,1750,784));
            }
            CHECK(!client::select_ambient_pair(ambient_scene({ambient_actor(0x15,{900,0,0}),ambient_actor(0x16,{1000,0,0})},now),now,generation,1750,4000));
            AmbientState visible; visible.sight=true;
            CHECK(client::select_ambient_pair(ambient_scene({ambient_actor(0x15,{900,0,0},visible),ambient_actor(0x16,{1000,0,0},visible)},now),now,generation,1750,4000));
            CHECK(!client::select_ambient_pair(ambient_scene({ambient_actor(0x15,{-500,0,0}),ambient_actor(0x16,{500,0,0})},now),now,generation,1750,784));
            CHECK(!client::select_ambient_pair(ambient_scene({first,second},now,core::RuntimeVariant::vr),now,generation,1750,784));
            const auto hmd=core::TimedPose{pose({}),now,50ms,4};
            CHECK(client::select_ambient_pair(ambient_scene({first,second},now,core::RuntimeVariant::vr,hmd),now,generation,1750,784));
            CHECK(!client::select_ambient_pair(ambient_scene({first,second},now,core::RuntimeVariant::vr,hmd),now+51ms,generation,1750,784));
            CHECK(!client::select_ambient_pair(ambient_scene({first,second},now,core::RuntimeVariant::vr,
                core::TimedPose{pose({}),now,50ms,3}),now,generation,1750,784));
            std::vector<core::ActorSnapshot> crowded{first};
            AmbientState creature; creature.race="MoleratRace";
            for (std::uint32_t i=0;i<14;++i) crowded.push_back(ambient_actor(0x100+i,{double(i+1),0,0},creature));
            crowded.push_back(second);
            CHECK(!client::select_ambient_pair(ambient_scene(crowded,now),now,generation,1750,784));
            CHECK(!client::ambient_player_voice_active(false,false,false));
            CHECK(client::ambient_player_voice_active(true,false,false)); // Manual PTT owns recording immediately.
            CHECK(!client::ambient_player_voice_active(true,true,false)); // Passive open mic does not consume the idle opportunity.
            CHECK(client::ambient_player_voice_active(true,true,true));
            CHECK(client::ambient_actor_class_supported("HandyRace"));
            CHECK(client::ambient_actor_class_supported("ProtectronRace"));
            CHECK(!client::ambient_actor_class_supported("FeralGhoulRace"));
            CHECK(!client::ambient_actor_class_supported("DeathclawRace"));
            CHECK(!client::ambient_actor_class_supported(""));
        }
        const auto api_now=core::SnapshotClock::now();
        const auto api_flat=snapshot(core::RuntimeVariant::flat,api_now);
        CHECK(integration::external_actor(api_flat,2,api_now,100)->form_id()==2);
        CHECK(!integration::external_actor(api_flat,0x1234,api_now,100));
        CHECK(!integration::external_actor(api_flat,0x14,api_now,100));
        CHECK(!integration::external_actor(api_flat,2,api_now,1));
        CHECK(!integration::external_actor(api_flat,2,api_now-1ms,100));
        CHECK(!integration::external_actor(api_flat,2,api_now+101ms,100));
        CHECK(!integration::external_actor(api_flat,2,api_now,0));
        CHECK(!integration::external_actor(snapshot(core::RuntimeVariant::vr,api_now),2,api_now,100));
        const auto api_vr=snapshot(core::RuntimeVariant::vr,api_now,core::TimedPose{pose({5,2,0}),api_now,50ms,4});
        CHECK(integration::external_actor(api_vr,2,api_now,1)->form_id()==2);
        CHECK(!integration::external_actor(api_vr,2,api_now+51ms,1));
        const auto api_stale=snapshot(core::RuntimeVariant::vr,api_now,core::TimedPose{pose({5,2,0}),api_now,50ms,3});
        CHECK(!integration::external_actor(api_stale,2,api_now,1));
        std::vector<core::ActorSnapshot> crowded_actors;
        AmbientState in_area; in_area.plugin="Actors.esm";
        for (std::uint32_t id=1; id<=20; ++id) // Snapshot order is farthest first.
            crowded_actors.push_back(ambient_actor(id+100,core::Vec3{double(21-id),0,0},in_area));
        const core::RuntimeSnapshot crowded{core::Game::fallout4,core::RuntimeVariant::flat,
            core::RuntimeGeneration::initial(),1,core::SnapshotClock::now(),pose({}),std::nullopt,
            std::nullopt,std::nullopt,core::ActorSnapshot{0x14,"Player",{},"Fallout4.esm","save-a"},crowded_actors};
        const auto selected=[](const core::ActorSnapshot& actor) {
            return actor.form_id()==120 && actor.origin_plugin()=="Actors.esm" && actor.playthrough_id()=="save-a";
        };
        const auto crowded_packet=targeting::context_participants(crowded,100,selected);
        CHECK(crowded_packet.size()==16);
        CHECK(crowded_packet.front()==&crowded.actors().back());
        CHECK(crowded_packet[1]->form_id()==119);
        CHECK(crowded_packet[15]->form_id()==105); // The nearest 15 bystanders follow the selected NPC.
        CHECK(targeting::context_participants(crowded,0,selected).size()==1);
        CHECK(targeting::context_participants(crowded,0).empty());
        CHECK(targeting::context_participants(crowded,100).front()->form_id()==120);
        CHECK(crowded.actors().front().form_id()==101); // Ordering never mutates the owned snapshot.
        bool missing_rejected{};
        try { (void)targeting::context_participants(crowded,100,[](const auto& actor){return actor.form_id()==999;}); }
        catch(const std::invalid_argument&) {missing_rejected=true;}
        CHECK(missing_rejected);
        for (const auto& unavailable : {
                core::ActorSnapshot{120,"NPC",{},"Actors.esm","save-a",false},
                core::ActorSnapshot{120,"NPC",{},"Actors.esm","other-save"},
                core::ActorSnapshot{120,"NPC",{},"Other.esm","save-a"}}) {
            const core::RuntimeSnapshot invalid_target{core::Game::fallout4,core::RuntimeVariant::flat,
                core::RuntimeGeneration::initial(),1,core::SnapshotClock::now(),pose({}),std::nullopt,
                std::nullopt,std::nullopt,core::ActorSnapshot{0x14,"Player",{},"Fallout4.esm","save-a"},{unavailable}};
            bool rejected{};
            try { (void)targeting::context_participants(invalid_target,100,selected); }
            catch(const std::invalid_argument&) {rejected=true;}
            CHECK(rejected);
        }
        CHECK(targeting::context_participants(crowded,100,[](const auto& actor){return actor.form_id()==0x14;}).size()==16);
        {
            const auto at=core::SnapshotClock::now();
            AmbientState dead,no_area,other_save;dead.alive=false;dead.life="dead";no_area.area=false;other_save.save="other-save";
            const auto piper=ambient_actor(0x2F1,{150,0,0}),nick=ambient_actor(0x2F2,{200,0,0});
            const auto scene=ambient_scene({ambient_actor(0x2F3,{1000,0,0}),ambient_actor(0x2F4,{400.0,0,0}),
                ambient_actor(0x2F5,{50,0,0},dead),ambient_actor(0x2F6,{60,0,0},no_area),
                ambient_actor(0x2F7,{70,0,0},other_save),nick,piper},at);
            const auto ids=[](const auto& packet){std::vector<std::uint32_t> out;
                for(const auto* actor:packet) out.push_back(actor->form_id());return out;};
            const auto selected_id=[](std::uint32_t id){return [id](const core::ActorSnapshot& actor){return actor.form_id()==id;};};
            const auto piper_selected=selected_id(0x2F1);
            CHECK(ids(targeting::context_participants(scene,1050,piper_selected,"WHISPER"))==std::vector<std::uint32_t>{0x2F1});
            CHECK((ids(targeting::context_participants(scene,1050,piper_selected,"CLOSE"))==std::vector<std::uint32_t>{0x2F1,0x2F2}));
            CHECK(ids(targeting::context_participants(scene,1050,{},"CLOSE"))==(std::vector<std::uint32_t>{0x2F1,0x2F2}));
            CHECK(targeting::context_participants(scene,1050,{},"WHISPER").empty()); // No implicit Whisper listener.
            CHECK(targeting::context_participants(scene,1050,selected_id(0x14),"WHISPER").empty());
            CHECK(ids(targeting::context_participants(scene,1050,selected_id(0x2F2),"WHISPER"))==std::vector<std::uint32_t>{0x2F2});
            // Standard and Shout keep the caller's radius; bystanders need area proof and come nearest first.
            const auto standard=ids(targeting::context_participants(scene,1050,piper_selected));
            CHECK((standard==std::vector<std::uint32_t>{0x2F1,0x2F2,0x2F4,0x2F3}));
            CHECK(ids(targeting::context_participants(scene,1050,piper_selected,"STANDARD"))==standard);
            CHECK(ids(targeting::context_participants(scene,1050,piper_selected,"SHOUT"))==standard);
            CHECK(ids(targeting::context_participants(scene,1050,{},"SHOUT"))==ids(targeting::context_participants(scene,1050)));
            CHECK(targeting::context_participants(scene,0,piper_selected,"STANDARD").size()==1);
            for(const auto mode:{"WHISPER","CLOSE"}) {
                for(const std::uint32_t refused:{0x2F4u,0x2F5u,0x2F6u,0x2F7u,0x999u}) {
                    bool rejected{};
                    try{(void)targeting::context_participants(scene,1050,selected_id(refused),mode);}
                    catch(const std::invalid_argument&){rejected=true;}
                    CHECK(rejected); // Out of proportional Whisper/Close range, dead, no area proof, foreign save or absent: fail closed.
                }
            }
            CHECK(ids(targeting::context_participants(scene,1050,selected_id(0x2F6)))==
                (std::vector<std::uint32_t>{0x2F6,0x2F1,0x2F2,0x2F4,0x2F3})); // The addressed actor stays area-agnostic.
            // A94-3: beyond half the distance a blocked wall ray drops a bystander; near, unsampled and addressed stay.
            const auto walled=[&](std::uint32_t id,double x,std::optional<bool> clear){
                return ambient_actor(id,{x,0,0}).with_hearing_path_clear(clear);};
            const auto walls=ambient_scene({walled(0x2FA,800,false),walled(0x2FB,400,false),walled(0x2FC,900,std::nullopt),
                walled(0x2FD,700,true)},at);
            CHECK((ids(targeting::context_participants(walls,1050))==std::vector<std::uint32_t>{0x2FB,0x2FD,0x2FC}));
            CHECK((ids(targeting::context_participants(walls,1050,{},"SHOUT"))==std::vector<std::uint32_t>{0x2FB,0x2FD,0x2FC}));
            CHECK((ids(targeting::context_participants(walls,1050,selected_id(0x2FA)))==
                std::vector<std::uint32_t>{0x2FA,0x2FB,0x2FD,0x2FC}));
            CHECK(ids(targeting::context_participants(walls,2100,{},"SHOUT")).size()==4); // Inside half of the Shout range.
            // Simulated VR geometry only: the HMD leans 200 units toward an actor the body cannot reach in Whisper/Close range.
            const auto hmd=core::TimedPose{pose({200,0,0}),at,50ms,4};
            const auto vr=ambient_scene({ambient_actor(0x2F8,{450,0,0}),ambient_actor(0x2F9,{-200,0,0})},
                at,core::RuntimeVariant::vr,hmd);
            const auto any=[](const core::ActorSnapshot&){return true;};
            const auto body_within=[&](const core::ActorSnapshot& actor){
                return targeting::distance(vr.player_pose().position(),actor.position())<=367.5;};
            const context::PlaythroughIdentity vr_save{"save-a"};
            CHECK(targeting::select_conversation(vr,vr_save,at,{367.5,75},any,any).target->identity().form().form_id()==0x2F8);
            CHECK(!targeting::select_conversation(vr,vr_save,at,{367.5,75},body_within,body_within).target);
            for(const auto mode:{"WHISPER","CLOSE"}) {
                bool rejected{};
                try{(void)targeting::context_participants(vr,1050,selected_id(0x2F8),mode);}
                catch(const std::invalid_argument&){rejected=true;}
                CHECK(rejected); // Server-visible range is the body pose, never the HMD.
                CHECK(ids(targeting::context_participants(vr,1050,selected_id(0x2F9),mode))==std::vector<std::uint32_t>{0x2F9});
            }
            CHECK(targeting::context_participants(vr,1050,selected_id(0x2F8),"SHOUT").size()==2);
        }
        CHECK(targeting::automatic_actor_class_supported("HumanRace", false));
        CHECK(targeting::automatic_actor_class_supported("GhoulRace", false));
        CHECK(targeting::automatic_actor_class_supported("SuperMutantRace", false));
        CHECK(targeting::automatic_actor_class_supported("SynthGen2Race", false));
        CHECK(targeting::automatic_actor_class_supported("HandyRace", true));
        CHECK(!targeting::automatic_actor_class_supported("DeathclawRace", false));
        CHECK(!targeting::automatic_actor_class_supported("", false));
        {
            // #727 Children NPC activation category: Auto / Manual (default) / Off.
            using synth::config::ChildActivationMode;
            CHECK(targeting::race_contains_child_ci("HumanChildRace"));
            CHECK(targeting::race_contains_child_ci("ghoulchildrace"));
            CHECK(!targeting::race_contains_child_ci("HumanRace"));
            CHECK(!targeting::race_contains_child_ci(""));
            const auto make_actor = [](std::uint32_t id, const char* name, const char* race) {
                return core::ActorSnapshot{id, name, {10, 0, 0}, "Fallout4.esm", "save-a",
                                           true, false, false, false, false, 1, race};
            };
            const auto adult = make_actor(0x301, "Piper", "HumanRace");
            const auto child_flag = make_actor(0x302, "Nat", "HumanRace").with_is_child(true);
            const auto child_race = make_actor(0x303, "Billy", "GhoulChildRace");
            CHECK(!adult.is_child() && !targeting::is_child_actor(adult));
            CHECK(child_flag.is_child() && targeting::is_child_actor(child_flag));
            CHECK(!child_race.is_child() && targeting::is_child_actor(child_race));
            for (const auto mode : {ChildActivationMode::automatic, ChildActivationMode::manual, ChildActivationMode::off}) {
                CHECK(targeting::child_activation_allowed(adult, mode, true));
                CHECK(targeting::child_activation_allowed(adult, mode, false));
            }
            for (const auto& child : {child_flag, child_race}) {
                CHECK(targeting::child_activation_allowed(child, ChildActivationMode::automatic, true));
                CHECK(targeting::child_activation_allowed(child, ChildActivationMode::automatic, false));
                CHECK(!targeting::child_activation_allowed(child, ChildActivationMode::manual, true));
                CHECK(targeting::child_activation_allowed(child, ChildActivationMode::manual, false));
                CHECK(!targeting::child_activation_allowed(child, ChildActivationMode::off, true));
                CHECK(!targeting::child_activation_allowed(child, ChildActivationMode::off, false));
            }
        }
        CHECK(targeting::dialogue_actor_available(actor_with_state("alive", "normal")));
        CHECK(targeting::dialogue_actor_available(actor_with_state("unknown", "unknown")));
        CHECK(!targeting::dialogue_actor_available(actor_with_state("unconscious", "normal")));
        CHECK(targeting::dialogue_actor_available(actor_with_state("restrained", "normal")));
        CHECK(!targeting::dialogue_actor_available(actor_with_state("bleedout", "normal")));
        CHECK(!targeting::dialogue_actor_available(actor_with_state("alive", "sleeping")));
        CHECK(!targeting::dialogue_actor_available(actor_with_state("alive", "want_to_sleep")));
        const auto now = core::SnapshotClock::now();
        const context::PlaythroughIdentity save{"save-a"};
        auto flat = snapshot(core::RuntimeVariant::flat, now);
        const auto copied = std::make_shared<const core::RuntimeSnapshot>(flat);
        core::AutomaticDiaryQueue diaries{core::RuntimeGeneration::initial()};
        core::AutomaticDiaryQueue other_generation{core::RuntimeGeneration::from_value(2)};
        CHECK(!other_generation.push(copied, core::RestStart::sleep, now));
        CHECK(!diaries.push(nullptr, core::RestStart::sleep, now));
        CHECK(!diaries.push(copied, static_cast<core::RestStart>(0), now));
        CHECK(!diaries.push(copied, core::RestStart::sleep, now - 1ms));
        CHECK(!diaries.push(copied, core::RestStart::sleep, now + 2min));
        for (std::size_t i = 0; i < core::AutomaticDiaryQueue::capacity; ++i)
            CHECK(diaries.push(copied, i % 2 ? core::RestStart::wait : core::RestStart::sleep, now));
        CHECK(!diaries.push(copied, core::RestStart::sleep, now));
        CHECK(diaries.front()->snapshot == copied);
        CHECK(diaries.front()->reason == core::RestStart::sleep);
        diaries.pop();
        CHECK(diaries.front()->reason == core::RestStart::wait);
        CHECK(diaries.expire(now + 2min - 1ms) == 0);
        CHECK(diaries.expire(now + 2min) == 15);
        CHECK(diaries.front() == nullptr);
        diaries.pop();
        CHECK(diaries.push(copied, core::RestStart::wait, now));
        diaries.clear();
        CHECK(diaries.size() == 0);
        CHECK(!targeting::select_flat_crosshair(flat, save, {100, 3}).target);
        const auto picked = flat.with_picked_actor(flat.actors()[1]);
        const auto ray = targeting::select_flat_crosshair(picked, save, {100, 3});
        CHECK(ray.status == targeting::TargetingStatus::selected);
        CHECK(ray.target->identity().form().form_id() == 1);
        CHECK(picked.picked_actor_form_id() == 1U);
        CHECK(!flat.picked_actor_form_id());
        CHECK(!targeting::select_flat_crosshair(picked.with_picked_actor(std::nullopt), save).target);
        CHECK(!targeting::select_flat_crosshair(picked, save, {1, 3}).target);
        CHECK(!targeting::select_flat_crosshair(picked, save, {}, [](const auto&) { return false; }).target);
        const auto eligible = [](const auto&) { return true; };
        bool nearby{};
        CHECK(targeting::select_conversation(flat, save, now, {100, 0}, eligible, eligible, &nearby)
            .target->identity().form().form_id() == 2);
        CHECK(nearby); // A crosshair miss no longer prevents ordinary conversation.
        CHECK(targeting::select_conversation(picked, save, now, {100, 0}, eligible, eligible, &nearby)
            .target->identity().form().form_id() == picked.picked_actor_form_id());
        CHECK(!nearby);
        CHECK(!targeting::select_conversation(flat, save, now, {1, 0}, eligible, eligible).target);
        CHECK(!targeting::select_conversation(flat, save, now, {100, 0}, eligible,
            [](const auto&) { return false; }).target);
        // Non-pointed hearing must not reject Fallout's conversational robots simply
        // because their native race editor IDs lack the word "robot".
        for (const auto race : {"HandyRace", "ProtectronRace", "AssaultronRace", "EyebotRace", "SentryBotRace"}) {
            AmbientState robot; robot.race=race;
            const auto behind_robot=ambient_scene({ambient_actor(60,{-1000,0,0},robot)},now);
            const auto heard=[&](const auto& actor) { return actor.conversation_area_available() &&
                targeting::dialogue_actor_available(actor) &&
                targeting::automatic_actor_class_supported(actor.race(),false) &&
                targeting::player_speech_audible(1750,targeting::distance({},actor.position())); };
            const auto selected_robot=targeting::select_conversation(behind_robot,save,now,{1750,0},eligible,heard);
            CHECK(selected_robot.target && selected_robot.target->identity().form().form_id()==60);
            auto crowd=ambient_scene({ambient_actor(60,{-1000,0,0},robot),ambient_actor(61,{1200,0,0})},now);
            CHECK(targeting::select_conversation(crowd.with_picked_actor(crowd.actors()[1]),save,now,
                {1750,0},eligible,heard).target->identity().form().form_id()==61);
        }
        CHECK(!targeting::automatic_actor_class_supported("FeralGhoulRace",false));
        CHECK(!targeting::automatic_actor_class_supported("DogmeatRace",false));
        CHECK(targeting::automatic_actor_class_supported("DogmeatRace",true));
        CHECK(targeting::conversation_range(1050, "STANDARD") == 1050.0);
        CHECK(targeting::conversation_range(1050, "SHOUT") == 2100.0);
        CHECK(std::abs(targeting::conversation_range(1050, "WHISPER") - 367.5) < 1e-6);
        CHECK(std::abs(targeting::conversation_range(1750, "CLOSE") - 350.0) < 1e-6);
        CHECK(std::abs(targeting::conversation_range(1050, "STANDARD", true) - 525.0) < 1e-6);
        CHECK(std::abs(targeting::conversation_range(1050, "WHISPER", true) - 183.75) < 1e-6);
        CHECK(std::abs(targeting::conversation_range(1050, "SHOUT", true) - 1050.0) < 1e-6);
        // Wall-occlusion halving in player_speech_audible: inside half range always audible; beyond half requires LOS.
        CHECK(targeting::player_speech_audible(1000, 500, false));
        CHECK(!targeting::player_speech_audible(1000, 501, false));
        CHECK(targeting::player_speech_audible(1000, 900, true));
        CHECK(targeting::player_speech_audible(1000, 900, std::nullopt));
        CHECK(targeting::nearby_conversation_audible(1050, 784, 784, std::nullopt));
        CHECK(!targeting::nearby_conversation_audible(1050, 784, 785, std::nullopt));
        CHECK(targeting::nearby_conversation_audible(1050, 784, 900, true));
        CHECK(!targeting::nearby_conversation_audible(1050, 784, 900, false));
        CHECK(!targeting::nearby_conversation_audible(200, 784, 201, true));
        CHECK(targeting::player_speech_audible(1750, 1000));
        CHECK(!targeting::player_speech_audible(1750, 1751));
        CHECK(!targeting::player_speech_audible(0, 0));
        CHECK(!targeting::player_speech_audible(1750, -1));
        CHECK(!targeting::player_speech_audible(1750, std::numeric_limits<double>::infinity()));
        const auto heard_behind=ambient_scene({ambient_actor(60,{-1000,0,0})}, now);
        CHECK(targeting::select_conversation(heard_behind, save, now, {1750, 0}, eligible,
            [](const auto& actor) { return actor.conversation_area_available() &&
                targeting::dialogue_actor_available(actor) && targeting::player_speech_audible(1750,
                    targeting::distance({},actor.position())); }).target->identity().form().form_id()==60);
        CHECK(!flat.actors()[0].conversation_area_available()); // Missing native area proof fails closed.
        const std::vector<core::ActorSnapshot> behind_actors{
            {8, "Behind", {-20, 0, 0}, "Actors.esm", "save-a"},
            {7, "Beside", {0, 20, 0}, "Actors.esm", "save-a"},
            {9, "Ahead", {40, 0, 0}, "Actors.esm", "save-a"}};
        const core::RuntimeSnapshot behind{core::Game::fallout4, core::RuntimeVariant::flat,
            core::RuntimeGeneration::initial(), 4, now, pose({}), {}, {}, {}, flat.player(), behind_actors};
        CHECK(targeting::select_conversation(behind, save, now, {100, 0}, eligible, eligible)
            .target->identity().form().form_id() == 7); // Stable FormID tie, not gaze direction.
        CHECK(targeting::select_conversation(behind, save, now, {100, 0}, eligible,
            [](const auto& actor) { return actor.form_id() != 7; })
            .target->identity().form().form_id() == 8);
        CHECK(targeting::select_conversation(behind.with_picked_actor(behind_actors[2]), save, now,
            {100, 0}, eligible, eligible).target->identity().form().form_id() == 9);
        const core::ActorSnapshot outside{900, "picked outside discovery", {10, 20, 0}, "Actors.esm", "save-a"};
        const auto reserved = flat.with_picked_actor(outside);
        CHECK(targeting::select_flat_crosshair(reserved, save, {100, 0}).target->identity().form().form_id() == 900);
        CHECK(reserved.actors_observation() == "partial");
        CHECK(reserved.with_actor_details(900, outside).picked_actor_form_id() == 900U);
        CHECK(reserved.with_requested_actor(flat.actors()[0]).picked_actor_form_id() == 900U);
        auto full_crowd=crowded_actors;
        for (std::uint32_t id=121; id<=164; ++id)
            full_crowd.emplace_back(id,"Crowd",core::Vec3{1,0,0},"Actors.esm","save-a");
        const core::RuntimeSnapshot full{core::Game::fallout4,core::RuntimeVariant::flat,
            core::RuntimeGeneration::initial(),4,now,pose({}),{},{},{},flat.player(),full_crowd};
        const auto exact=full.with_picked_actor(outside);
        CHECK(exact.actors().size()==64);
        CHECK(exact.actors().front().form_id()==900);
        CHECK(targeting::select_flat_crosshair(exact,save).target->identity().form().form_id()==900);
        CHECK(full.actors().size()==64 && !full.picked_actor_form_id());
        bool foreign_pick_rejected{};
        try { (void)flat.with_picked_actor(core::ActorSnapshot{901,"Foreign",{},"Actors.esm","other"}); }
        catch(const std::invalid_argument&) { foreign_pick_rejected=true; }
        CHECK(foreign_pick_rejected);
        core::PickedReferenceMailbox mailbox;
        CHECK(!mailbox.read());
        CHECK(!mailbox.record(mailbox.stamp(), 42));
        mailbox.arm();
        CHECK(!mailbox.read());
        const auto old = mailbox.stamp();
        CHECK(mailbox.record(old, 42));
        CHECK(mailbox.read() == 42U);
        CHECK(!mailbox.record(old, 99));
        CHECK(mailbox.read() == 42U);
        CHECK(mailbox.record(mailbox.stamp(), 0));
        CHECK(mailbox.read() == 0U);
        const auto prior_save = mailbox.stamp();
        mailbox.invalidate();
        CHECK(!mailbox.read());
        mailbox.arm();
        CHECK(!mailbox.record(prior_save, 42));
        CHECK(!mailbox.read());
        CHECK(mailbox.record(mailbox.stamp(), 77));
        mailbox.arm();
        CHECK(mailbox.read() == 77U);
        const auto before_repeat=mailbox.stamp();
        CHECK(mailbox.record(before_repeat,77));
        CHECK(mailbox.stamp()!=before_repeat);
        CHECK(!mailbox.record(before_repeat,99));
        CHECK(mailbox.read()==77U);
        const auto nearest = targeting::select_nearest(flat, save, {}, 20);
        CHECK(nearest.target->identity().form().form_id() == 2);
        const auto audience = targeting::build_audience(flat, save, {}, 20, 2);
        CHECK(audience.members().size() == 2);

        auto fresh_vr = snapshot(core::RuntimeVariant::vr, now,
            core::TimedPose{pose({0, 0, 0}), now, 20ms, 4});
        CHECK(targeting::select_vr_hmd_gaze(fresh_vr, save, now + 10ms, {100, 3}).status ==
              targeting::TargetingStatus::selected);
        CHECK(targeting::select_vr_hmd_gaze(fresh_vr, save, now + 21ms, {100, 3}).status ==
              targeting::TargetingStatus::stale_pose);
        CHECK(targeting::select_conversation(fresh_vr, save, now + 21ms, {100, 3}, eligible, eligible).status ==
              targeting::TargetingStatus::stale_pose);
        targeting::ControllerRay controller{targeting::Hand::right,
            core::TimedPose{pose({}, {0, 1, 0}), now, 20ms, 4}, true};
        CHECK(targeting::select_vr_controller_ray(fresh_vr, save, controller, now + 5ms, {100, 3})
                  .target->identity().form().form_id() == 3);
        targeting::ControllerRay old_frame{targeting::Hand::right,
            core::TimedPose{pose({}), now, 20ms, 3}, true};
        CHECK(targeting::select_vr_controller_ray(fresh_vr, save, old_frame, now + 5ms).status ==
              targeting::TargetingStatus::stale_pose);
        CHECK(targeting::select_flat_crosshair(flat, context::PlaythroughIdentity{"other"}).status ==
              targeting::TargetingStatus::identity_mismatch);
        {
            // Talking objects: exact identity, no guessing, no actors, no stacks.
            using namespace synth::core;
            const auto at = SnapshotClock::now();
            const std::vector<LoadedPlugin> plugins{{"Fallout4.esm", false, 0, 0, 0, "00"}, {"Mod.esl", true, 0, 0, 0x123, "FE123"}};
            const auto make = [&](std::vector<NearbyItemSnapshot> items, std::vector<PointOfInterestSnapshot> points) {
                return RuntimeSnapshot{Game::fallout4, RuntimeVariant::flat, RuntimeGeneration::initial(), 4, at, pose({}), std::nullopt,
                    std::nullopt, std::nullopt, ActorSnapshot{0x14, "Sole Survivor", {}, "Fallout4.esm", "save-a"}, {}, 0,
                    std::nullopt, plugins, {}, std::move(items), std::move(points)};
            };
            const auto terminal = [](std::uint32_t id, double distance, bool looking) {
                return PointOfInterestSnapshot{id, 0x00014E3A, 0x00018AA2, std::string{"Fallout4.esm"}, "Fallout4.esm", "Fallout4.esm",
                    "Wall Terminal", "terminal", {10, 0, 0}, distance, false, looking};
            };
            const auto item = [](std::uint32_t id, std::optional<std::string> plugin, std::uint32_t count, bool held, bool looking) {
                return NearbyItemSnapshot{id, 0x00004822, 0x00018AA2, std::move(plugin), "Fallout4.esm", "Fallout4.esm", "Holotape",
                    {5, 0, 0}, 80.0, 0.1, count, 1, 43, false, looking, held};
            };
            const auto one = make({}, {terminal(0x000A1B2C, 120, true)});
            const auto found = scan_talking_object(one);
            CHECK(found.status == TalkingObjectScanStatus::found);
            CHECK(found.object->kind == TalkingObjectKind::terminal);
            CHECK(found.object->identity.ref_plugin == std::optional<std::string>{"Fallout4.esm"});
            CHECK(found.object->identity.ref_id == 0x000A1B2C && found.object->identity.base_id == 0x00014E3A);
            CHECK(talking_object_wire_id(found.object->identity.ref_id) == "0x000A1B2C");
            CHECK(scan_talking_object(make({}, {terminal(0x000A1B2C, 120, false)})).status == TalkingObjectScanStatus::none);
            CHECK(scan_talking_object(make({}, {terminal(0x000A1B2C, 400, true)})).status == TalkingObjectScanStatus::none);
            CHECK(scan_talking_object(make({}, {terminal(0x000A1B2C, 120, true), terminal(0x000A1B2D, 140, true)})).status == TalkingObjectScanStatus::ambiguous);
            const auto separated = scan_talking_object(make({}, {terminal(0x000A1B2C, 120, true), terminal(0x000A1B2D, 200, true)}));
            CHECK(separated.status == TalkingObjectScanStatus::found && separated.object->identity.ref_id == 0x000A1B2C);
            // A runtime-created reference needs the 0xFF prefix and no plugin; a count above one is a stack.
            const auto runtime = scan_talking_object(make({item(0xFF001234, std::nullopt, 1, false, true)}, {}));
            CHECK(runtime.status == TalkingObjectScanStatus::found && runtime.object->identity.runtime_created());
            CHECK(runtime.object->identity.ref_id == 0xFF001234);
            CHECK(scan_talking_object(make({item(0xFF001234, std::nullopt, 2, false, true)}, {})).status == TalkingObjectScanStatus::none);
            CHECK(scan_talking_object(make({item(0x00001234, std::nullopt, 1, false, true)}, {})).status == TalkingObjectScanStatus::none);
            CHECK(scan_talking_object(make({item(0xFF001234, std::string{"Fallout4.esm"}, 1, false, true)}, {})).status == TalkingObjectScanStatus::none);
            // A held item wins over an aimed terminal; two held items refuse.
            const auto held = scan_talking_object(make({item(0xFF001234, std::nullopt, 1, true, false)}, {terminal(0x000A1B2C, 120, true)}));
            CHECK(held.status == TalkingObjectScanStatus::found && held.object->identity.runtime_created());
            CHECK(scan_talking_object(make({item(0xFF001234, std::nullopt, 1, true, false), item(0xFF001235, std::nullopt, 1, true, false)}, {})).status
                  == TalkingObjectScanStatus::ambiguous);
            // Light plugin references decode to their 12-bit local ID; a plugin missing from the manifest is no identity.
            CHECK(talking_object_identity(0xFE123ABC, std::string{"Mod.esl"}, 0x00014E3A, "Fallout4.esm", plugins)->ref_id == 0xABC);
            CHECK(!talking_object_identity(0x05000001, std::string{"Missing.esp"}, 0x00014E3A, "Fallout4.esm", plugins));
            CHECK(!talking_object_identity(0xFF000001, std::nullopt, 0xFF000002, "Fallout4.esm", plugins));
            // The same reference listed as an item and as a point of interest is one object, not an ambiguity.
            const auto duplicate = make({item(0xFF001234, std::nullopt, 1, false, true)},
                {PointOfInterestSnapshot{0xFF001234, 0x00004822, 0x00018AA2, std::nullopt, "Fallout4.esm", "Fallout4.esm", "Holotape", "activator", {5, 0, 0}, 80.0, false, true}});
            CHECK(scan_talking_object(duplicate).status == TalkingObjectScanStatus::found);
            // Re-locating requires the exact identity; another terminal with the same base is never adopted.
            CHECK(locate_talking_object(one, found.object->identity));
            auto other = found.object->identity;
            other.ref_id = 0x000A1B2D;
            CHECK(!locate_talking_object(one, other));
            CHECK(locate_talking_object(make({}, {terminal(0x000A1B2C, 340, false)}), found.object->identity));
            CHECK(!locate_talking_object(make({}, {terminal(0x000A1B2C, 360, false)}), found.object->identity));
        }
        std::cout << "targeting tests passed (" << checks << " checks)\n";
        return 0;
    } catch (const std::exception& error) { std::cerr << error.what() << '\n'; return 1; }
}
