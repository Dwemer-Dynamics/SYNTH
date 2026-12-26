#include "protocol/v1_codec.hpp"
#include "actions/player_confirm.hpp"
#if defined(_WIN32)
#ifndef NOMINMAX
#define NOMINMAX
#endif
#include "client/context_publication.hpp"
#endif
#include "client/npc_action.hpp"
#include "client/wait_action.hpp"
#include "client/speech_receipts.hpp"
#include "client/location_export.hpp"
#include "core/config.hpp"
#include "core/task_lanes.hpp"
#include "core/vr_native_context.hpp"
#include <algorithm>
#include <fstream>
#include <iostream>
#include <iterator>
#include <set>
#include <sstream>
#include <stdexcept>
#include <string>
#include <vector>

namespace {
// Protect numeric fidelity, unavailable entries and the enrichment identity boundary without an engine.
void actor_stats_tests() {
    using namespace synth;
    core::ActorStats values{};
    values[0]=core::ActorStatValue{0,1.5};
    core::ActorSnapshot actor{0x2F1F,"Piper",{},"Fallout4.esm","stats-save"};
    auto observed=actor.with_actor_stats(values);
    if (actor.with_details_from(observed).actor_stats()[0]->current!=1.5 || actor.actor_stats()[0])
        throw std::runtime_error{"stat enrichment leaked or lost values"};
    protocol_native::ActorState state;state.actor_stats=observed.actor_stats();
    const auto wire=protocol_native::actor_state_value(state);
    const auto& special=protocol_native::required(protocol_native::required(wire,"actor_stats"),"special");
    if (json::write(protocol_native::required(special,"strength"))!="{\"base\":0,\"current\":1.5}" ||
        !protocol_native::required(special,"luck").is_null()) throw std::runtime_error{"zero/fraction/unknown lost"};
    state.actor_stats=core::ActorStats{};
    if (json::write(protocol_native::required(protocol_native::actor_state_value(state),"actor_stats"))!=
        "{\"observation\":\"unavailable\"}") throw std::runtime_error{"unread stats claimed an observation"};
    bool refused=false;
    try { (void)actor.with_details_from(core::ActorSnapshot{0x2F20,"Piper",{},"Fallout4.esm","stats-save"}.with_actor_stats(values)); }
    catch (const std::invalid_argument&) { refused=true; }
    if (!refused) throw std::runtime_error{"same-name stat owner accepted"};
    values[0]=core::ActorStatValue{0,std::numeric_limits<double>::infinity()};refused=false;
    try { (void)actor.with_actor_stats(values); } catch (const std::invalid_argument&) { refused=true; }
    if (!refused) throw std::runtime_error{"non-finite stat accepted"};
}

// identity.runtime_actors: the register wire equals the shared fixture, the other events need the capability, the result
// detail parses, the init grant is read, and only a named 0xFF context reference is typed.
void runtime_actor_tests(const std::string& root) {
    using namespace synth;
    const auto read=[&](const std::string& name){
        std::ifstream in{root+"/../protocol/v2/fixtures/valid/"+name};std::stringstream text;text<<in.rdbuf();return text.str();};
    protocol_native::EventContext context{"session:flat:fixture","req-ract-register-1","turn-req-ract-register-1","flat","0.1.0",
        "1.10.163",2,{"dialogue.text","dialogue.turn_ownership","identity.runtime_actors"},2,0};
    core::RuntimeActorRegistration settler;
    settler.id=*core::parse_runtime_actor_id("0b9c1d2e-3f40-4a51-8b62-73c84d95e6f7");
    settler.details.form_id=0xFF001234;settler.details.name="Settler";settler.details.sex="female";
    settler.details.race=core::PluginLocal{"Fallout4.esm",0x013746};
    settler.details.template_root=core::PluginLocal{"Fallout4.esm",0x0A1B2C};
    std::array<std::uint8_t,32> print{};print.fill(0xAA);settler.details.fingerprint=print;
    settler.claim_hint=0xFF001111;settler.details.spawn_kind="workshop_settler";
    settler.details.cell=core::PluginLocal{"Fallout4.esm",0x0A5F60};settler.details.worldspace=core::PluginLocal{"Fallout4.esm",0x3C};
    settler.details.gamets=123456;
    const std::vector one{settler};
    const auto encoded=json::parse(protocol_native::encode_runtime_actor_register(context,"playthrough-001",one));
    const auto fixture=json::parse(read("runtime-actor-register.json"));
    if (json::write(protocol_native::required(encoded,"payload"))!=json::write(protocol_native::required(fixture,"payload")) ||
        protocol_native::text(encoded,"type")!="runtime_actor_register")
        throw std::runtime_error{"runtime actor register wire differs from fixture"};
    const auto refused=[](auto&& call){ try { call(); } catch (const std::invalid_argument&) { return true; } return false; };
    auto plain=context;plain.capabilities={"dialogue.text","dialogue.turn_ownership"};
    if (!refused([&]{ (void)protocol_native::encode_runtime_actor_register(plain,"playthrough-001",one); }) ||
        !refused([&]{ auto bound=context;bound.context_sequence=3;(void)protocol_native::encode_runtime_actor_register(bound,"playthrough-001",one); }) ||
        !refused([&]{ (void)protocol_native::encode_runtime_actor_register(context,"playthrough-001",std::vector<core::RuntimeActorRegistration>(33,settler)); }) ||
        !refused([&]{ auto bad=settler;bad.details.form_id=0x00001234;(void)protocol_native::encode_runtime_actor_register(context,"playthrough-001",std::vector{bad}); }) ||
        !refused([&]{ auto bad=settler;bad.details.spawn_kind="dragon";(void)protocol_native::encode_runtime_actor_register(context,"playthrough-001",std::vector{bad}); }) ||
        !refused([&]{ (void)protocol_native::encode_runtime_actor_retire(context,"playthrough-001",core::RuntimeActorRetirement{settler.id,"dead"}); }))
        throw std::runtime_error{"unbounded or unnegotiated runtime actor event accepted"};
    const auto batch=json::parse(protocol_native::encode_runtime_actor_register(context,"playthrough-001",std::vector{settler,settler}));
    if (protocol_native::required(protocol_native::required(batch,"payload"),"actors").as_array().size()!=2)
        throw std::runtime_error{"runtime actor batch lost entries"};
    const auto retire=json::parse(protocol_native::encode_runtime_actor_retire(context,"playthrough-001",core::RuntimeActorRetirement{settler.id,"deleted"}));
    const std::vector<std::pair<core::PlaythroughUuid,std::uint32_t>> synced{{settler.id,0xFF001299}};
    const auto sync=json::parse(protocol_native::encode_runtime_actor_sync(context,"playthrough-001",synced));
    if (protocol_native::text(protocol_native::required(retire,"payload"),"reason")!="deleted" ||
        protocol_native::text(protocol_native::required(protocol_native::required(sync,"payload"),"actors").as_array().at(0),"form_id")!="0xFF001299")
        throw std::runtime_error{"runtime actor retire or sync wire is wrong"};

    std::istringstream register_lines{read("response-runtime-actor-register.ndjson")};
    std::vector<protocol_native::RuntimeActorResult> results;
    for (std::string line; std::getline(register_lines,line);) {
        if (line.empty()) continue;
        const auto decoded=protocol_native::decode_line(line);
        if (const auto* status=std::get_if<protocol_native::Status>(&decoded.payload))
            if (auto result=protocol_native::runtime_actor_result(*status)) results.push_back(*result);
    }
    if (results.size()!=2 || results[0].status!="registered" || results[0].actor_ref!="chr:41" ||
        results[1].status!="rejected" || results[1].reason!="registry_full" || !results[1].actor_ref.empty())
        throw std::runtime_error{"runtime actor results not read"};
    if (protocol_native::runtime_actor_result(protocol_native::Status{"save_created_accepted","{}"}) ||
        protocol_native::runtime_actor_result(protocol_native::Status{"runtime_actor_result","not json"}))
        throw std::runtime_error{"a foreign status read as a runtime actor result"};
    std::istringstream init_lines{read("response-init-runtime-actors.ndjson")};
    bool granted=false;
    for (std::string line; std::getline(init_lines,line);) {
        if (line.empty()) continue;
        const auto decoded=protocol_native::decode_line(line);
        if (const auto* status=std::get_if<protocol_native::Status>(&decoded.payload)) granted=status->runtime_actors;
    }
    if (!granted) throw std::runtime_error{"init runtime_actors grant not read"};

    protocol_native::Identity runtime{"0xFF001234","Fallout4.esm","playthrough-001","Settler","0b9c1d2e-3f40-4a51-8b62-73c84d95e6f7"};
    const auto typed=protocol_native::context_identity_value(runtime,true);
    if (protocol_native::text(typed,"reference_kind")!="runtime_actor" || protocol_native::text(typed,"runtime_actor_id")!=runtime.runtime_actor_id ||
        protocol_native::context_identity_value(runtime,false).find("reference_kind") ||
        protocol_native::context_identity_value(protocol_native::Identity{"0x0001A4B2","Fallout4.esm","playthrough-001","Preston","0b9c1d2e-3f40-4a51-8b62-73c84d95e6f7"},true).find("reference_kind"))
        throw std::runtime_error{"context reference typing is wrong"};
}

// The location catalog request: wire shape equal to the shared fixture's, bounds enforced before the server sees a record,
// and the export state machine's batching, pacing, answer counting and first-entry rules, all without an engine.
void location_catalog_tests(const std::string& root) {
    using namespace synth;
    using core::PluginForm;
    const auto form=[](std::uint32_t id){return PluginForm{"Fallout4.esm",id};};
    const auto location=[&](std::uint32_t id){
        core::CatalogLocation value;value.ref=form(id);value.name="Place";value.markers.push_back(
            core::CatalogMarker{core::CatalogMarkerType::location_center,form(0x0A1B10),form(0x1E5D),true,std::nullopt,{0.0,128.0,64.0},false});
        return value;
    };
    // Same data as protocol/v2/fixtures/valid/location-catalog-upsert.json (Dugout Inn), compared field by field.
    core::CatalogLocation dugout=location(0x395C);
    dugout.name="Dugout Inn";dugout.parent=form(0x2CEF);dugout.keywords={"LocTypeInn"};
    protocol_native::EventContext context{"session-flat-001","request-locations-002","turn-locations-001","flat","0.1.0","1.10.163",7,
        {"world.location_catalog"},2,0};
    protocol_native::LocationCatalogRequest upsert{protocol_native::LocationCatalogMode::upsert,"playthrough-001","",0,false,{dugout}};
    const auto encoded=json::parse(protocol_native::encode_location_catalog(context,upsert));
    std::ifstream in{root+"/../protocol/v2/fixtures/valid/location-catalog-upsert.json"};
    std::stringstream fixture_text;fixture_text<<in.rdbuf();
    const auto fixture=json::parse(fixture_text.str());
    const auto& have=protocol_native::required(protocol_native::required(encoded,"payload"),"locations").as_array().at(0);
    const auto& want=protocol_native::required(protocol_native::required(fixture,"payload"),"locations").as_array().at(0);
    for(const auto key:{"ref","name","parent_ref","keywords","markers"})
        if(json::write(protocol_native::required(have,key))!=json::write(protocol_native::required(want,key)))
            throw std::runtime_error{std::string{"location catalog wire differs from fixture: "}+key};
    if(protocol_native::text(encoded,"type")!="location_catalog" || protocol_native::integer(encoded,"context_sequence")!=0 ||
       protocol_native::required(protocol_native::required(encoded,"payload"),"mode").as_string()!="upsert" ||
       protocol_native::required(encoded,"payload").find("export_id"))
        throw std::runtime_error{"location catalog upsert envelope"};
    const auto refused=[&](auto change){
        auto bad=upsert;change(bad);bool thrown=false;
        try{(void)protocol_native::encode_location_catalog(context,bad);}catch(const std::invalid_argument&){thrown=true;}
        return thrown;
    };
    if(!refused([](auto& r){r.locations[0].name.clear();}) || !refused([](auto& r){r.locations[0].markers[0].worldspace=core::CatalogWorldspace{};}) ||
       !refused([](auto& r){r.locations[0].ref.local_form_id=0xFF000123U;}) || !refused([](auto& r){r.locations[0].markers[0].position.x=1e12;}) ||
       !refused([](auto& r){r.export_id="export-001";}) || !refused([](auto& r){r.locations.push_back(r.locations[0]);}) ||
       !refused([](auto& r){r.locations[0].keywords={"A","A"};}))
        throw std::runtime_error{"location catalog bound accepted"};
    auto unnegotiated=context;unnegotiated.capabilities.clear();bool thrown=false;
    try{(void)protocol_native::encode_location_catalog(unnegotiated,upsert);}catch(const std::invalid_argument&){thrown=true;}
    if(!thrown) throw std::runtime_error{"location catalog sent without the capability"};
    auto bound=context;bound.context_sequence=3;thrown=false;
    try{(void)protocol_native::encode_location_catalog(bound,upsert);}catch(const std::invalid_argument&){thrown=true;}
    if(!thrown) throw std::runtime_error{"location catalog bound to a context"};

    // Export: 120 readable, 3 unreadable and one record that breaks a bound -> keep sending after a failed batch without marking the export complete.
    client::LocationExport run{"playthrough-001"};
    std::vector<PluginForm> ids;for(std::uint32_t id=1;id<=124;++id) ids.push_back(form(id));
    const client::LocationExport::Reader reader=[&](const PluginForm& f)->std::optional<core::CatalogLocation>{
        if(f.local_form_id%40==0) return std::nullopt;                     // 40, 80, 120: unreadable
        auto value=location(f.local_form_id);if(f.local_form_id==7) value.name.clear();return value; // 7: unnamed, dropped
    };
    if(!run.begin("export-001",ids) || run.begin("export-002",ids)) throw std::runtime_error{"export start rules"};
    std::size_t batches=0,carried=0;bool final_seen=false;
    while(auto batch=run.next_batch(reader)){
        if(run.next_batch(reader)) throw std::runtime_error{"a batch was built before the previous answer"};
        if(batch->sequence!=batches || batch->locations.size()>core::maximum_catalog_batch || final_seen) throw std::runtime_error{"batch order"};
        final_seen=batch->final;carried+=batch->locations.size();++batches;
        const bool bad_answer=batches==2;                                  // the second batch fails at the server
        const std::size_t server_refused=batches==1?1U:0U;
        run.answered(client::LocationCatalogAnswer{!bad_answer,batch->locations.size(),batch->locations.size()-server_refused,server_refused,!bad_answer});
    }
    const auto& progress=run.progress();
    if(progress.running || final_seen || progress.message!="Incomplete" || batches!=3 || carried!=120 || progress.total!=124 || progress.sent!=124)
        throw std::runtime_error{"export batching"};
    if(progress.accepted!=69 || progress.refused!=55) throw std::runtime_error{"export counts"};
    // Stop ends the run after the batch on its way.
    client::LocationExport stopping{"playthrough-001"};
    if(!stopping.begin("export-003",ids)) throw std::runtime_error{"stopping export start"};
    auto first=stopping.next_batch(reader);stopping.stop();stopping.answered({true,first->locations.size(),first->locations.size(),0,true});
    if(stopping.next_batch(reader) || stopping.progress().running || stopping.progress().message!="Stopped") throw std::runtime_error{"export stop"};
    // An accepted-but-not-stored answer counts nothing as accepted, ends the run and leaves it re-runnable.
    client::LocationExport unstored{"playthrough-001"};
    if(!unstored.begin("export-004",ids)) throw std::runtime_error{"unstored export start"};
    auto held=unstored.next_batch(reader);unstored.answered({true,held->locations.size(),held->locations.size(),0,false});
    if(unstored.progress().running || !unstored.progress().server_not_storing || unstored.progress().accepted!=0 ||
       unstored.progress().message!="Server not storing locations yet" || unstored.next_batch(reader) || !unstored.begin("export-005",ids))
        throw std::runtime_error{"export against a server that does not store"};
    // First entry: once per session, never an unreadable or invalid location.
    client::LocationExport entry{"playthrough-001"};
    const auto once=entry.upsert_on_first_entry(form(0x395C),reader);
    if(!once || once->mode!=protocol_native::LocationCatalogMode::upsert || once->locations.size()!=1 || entry.upsert_on_first_entry(form(0x395C),reader) ||
       entry.upsert_on_first_entry(form(40),reader) || entry.upsert_on_first_entry(form(7),reader))
        throw std::runtime_error{"first-entry upsert"};
    // A malformed, truncated or foreign acknowledgement is a failed batch.
    client::RequestOutcome outcome;outcome.status=client::RequestStatus::complete;
    if(client::location_catalog_answer(outcome).accepted) throw std::runtime_error{"empty outcome accepted"};
    // A storing server's answer: stored true and the extra upsert counts are read as a stored batch.
    outcome.lines.push_back(protocol_native::decode_line(R"({"schema":"synth.response.line.v2","protocol_version":2,"type":"response_start","line_id":"l:start","request_id":"l","turn_id":"t","generation":2,"game":"fo4","runtime_variant":"flat","payload":{"server_version":"0.1.0"},"context_sequence":0})"));
    outcome.lines.push_back(protocol_native::decode_line(R"({"schema":"synth.response.line.v2","protocol_version":2,"type":"status","line_id":"l:status","request_id":"l","turn_id":"t","generation":2,"game":"fo4","runtime_variant":"flat","payload":{"code":"location_catalog_accepted","detail":"{\"received\":3,\"valid\":2,\"markers\":4,\"refused\":[{\"index\":1,\"reason\":\"unknown_plugin\"}],\"stored\":true,\"inserted\":1,\"updated\":0,\"unchanged\":1}"},"context_sequence":0})"));
    outcome.lines.push_back(protocol_native::decode_line(R"({"schema":"synth.response.line.v2","protocol_version":2,"type":"response_end","line_id":"l:end","request_id":"l","turn_id":"t","generation":2,"game":"fo4","runtime_variant":"flat","payload":{"status":"complete"},"context_sequence":0})"));
    const auto stored=client::location_catalog_answer(outcome);
    if(!stored.accepted || !stored.stored || stored.received!=3 || stored.valid!=2 || stored.refused!=1)
        throw std::runtime_error{"stored catalog answer"};
    client::LocationExport counted{"playthrough-001"};
    if(!counted.begin("export-006",{form(1),form(2),form(3)})) throw std::runtime_error{"counted export start"};
    auto three=counted.next_batch(reader);counted.answered(stored);
    if(!three || counted.progress().running || counted.progress().accepted!=2 || counted.progress().refused!=1 ||
       counted.progress().server_not_storing) throw std::runtime_error{"stored answer counts"};

    // location_sync, as the shared fixtures carry it: a verdict beside the grant, its reason present exactly when needed.
    const auto read=[&](const std::string& name){std::ifstream in{root+"/../protocol/v2/fixtures/"+name};return std::string{std::istreambuf_iterator<char>{in},{}};};
    const auto status_of=[&](const std::string& name){
        std::istringstream in{read(name)};std::string raw;std::getline(in,raw);std::getline(in,raw);
        return std::get<protocol_native::Status>(protocol_native::decode_line(raw).payload);
    };
    const auto needed=status_of("valid/response-init-location-sync.ndjson");
    if(!needed.location_catalog || !needed.location_sync || !needed.location_sync->needs_sync ||
       needed.location_sync->reason!=protocol_native::LocationSyncReason::load_order_changed) throw std::runtime_error{"location_sync needed"};
    const auto synced=status_of("valid/response-init-location-synced.ndjson");
    if(!synced.location_sync || synced.location_sync->needs_sync || synced.location_sync->reason!=protocol_native::LocationSyncReason::none)
        throw std::runtime_error{"location_sync synced"};
    for(const auto* name:{"invalid/response-init-location-sync-no-reason.ndjson","invalid/response-init-location-sync-stale-reason.ndjson",
                          "invalid/response-init-location-sync-unknown-reason.ndjson","invalid/response-init-location-sync-extra-key.ndjson",
                          "invalid/response-init-location-sync-without-catalog.ndjson"}){
        bool malformed=false;
        try{(void)status_of(name);}catch(const std::exception&){malformed=true;}
        if(!malformed) throw std::runtime_error{std::string{"malformed location_sync accepted: "}+name};
    }
}

// Condition wire shape, bounds and the capability gate, without an engine.
void actor_condition_tests() {
    using namespace synth;
    const auto require=[](bool value,const char* message){if(!value)throw std::runtime_error{message};};
    core::ActorCondition condition;
    condition.observed=true;condition.radiation_percent=62.5;
    condition.addictions.push_back({0x57A4C,"Fallout4.esm","Jet Addiction",false});
    condition.effects.push_back({0x57A4B,"Fallout4.esm","Psycho",true});
    condition.effects.push_back({0x10E8A2,"Fallout4.esm","Rad-X",false});
    condition.crippled_limbs={core::ActorCondition::Limb::left_leg,core::ActorCondition::Limb::right_arm};
    core::ActorSnapshot actor{0x2F1F,"Piper",{},"Fallout4.esm","cond-save"};
    auto observed=actor.with_actor_condition(condition);
    require(!actor.actor_condition() && actor.with_details_from(observed).actor_condition(),"condition enrichment leaked or lost");
    protocol_native::ActorState state;state.actor_condition=observed.actor_condition();
    const auto wire=protocol_native::actor_state_value(state);
    const auto& cond=protocol_native::required(wire,"actor_condition");
    require(protocol_native::text(cond,"observation")=="observed" && protocol_native::required(cond,"radiation_percent").as_double()==62.5,"radiation lost");
    require(json::write(protocol_native::required(cond,"crippled_limbs"))=="[\"left_leg\",\"right_arm\"]","limbs lost");
    require(json::write(protocol_native::required(cond,"effects")).find("\"kind\":\"chem\"")!=std::string::npos,"chem kind lost");
    require(json::write(protocol_native::required(cond,"addictions")).find("\"kind\"")==std::string::npos,"addiction carries a kind");
    core::ActorCondition none;
    state.actor_condition=none;
    require(json::write(protocol_native::required(protocol_native::actor_state_value(state),"actor_condition"))=="{\"observation\":\"unavailable\"}","unobserved read claimed an observation");
    auto expect_refused=[&](core::ActorCondition bad,const char* message) {
        bool refused=false;
        try { (void)core::ActorSnapshot{0x2F1F,"Piper",{},"Fallout4.esm","cond-save"}.with_actor_condition(std::move(bad)); }
        catch (const std::invalid_argument&) { refused=true; }
        require(refused,message);
    };
    auto bad=condition;bad.radiation_percent=101;expect_refused(bad,"out-of-range radiation accepted");
    bad=condition;bad.crippled_limbs={core::ActorCondition::Limb::head,core::ActorCondition::Limb::head};expect_refused(bad,"duplicate limb accepted");
    bad=condition;bad.effects.assign(9,condition.effects[0]);expect_refused(bad,"unbounded effects accepted");
    bad=condition;bad.addictions[0].name.assign(65,'x');expect_refused(bad,"long name accepted");
    bad=condition;bad.addictions[0].origin_plugin="a/b.esm";expect_refused(bad,"path-like plugin accepted");
    bad=none;bad.truncated=true;expect_refused(bad,"unobserved read carried a value");
    // Truncation never splits a multibyte character: 63 ASCII bytes then a 2-byte letter cuts back to 63.
    const auto cut=core::ActorConditionEntry::truncate_name(std::string(63,'a')+"Ã©Ã©");
    require(cut==std::string(63,'a'),"multibyte name split");
    require(core::ActorConditionEntry::truncate_name(std::string(64,'b')).size()==64,"short name shortened");
    // The game reports plugin file names as installed: an upper-case suffix is valid and serialised unchanged.
    auto upper=condition;upper.addictions[0].origin_plugin="Foo.ESP";upper.effects[0].origin_plugin="Bar.Esl";
    require(upper.valid(),"upper-case plugin suffix refused");
    state.actor_condition=upper;
    require(json::write(protocol_native::required(protocol_native::actor_state_value(state),"actor_condition")).find("\"Foo.ESP\"")!=std::string::npos,"upper-case plugin altered");
    upper.addictions[0].origin_plugin="Foo.esx";require(!upper.valid(),"unknown suffix accepted");
}

void verified_wait_tests() {
    using namespace synth;
    const auto require=[](bool value,const char* message){if(!value)throw std::runtime_error{message};};
    core::CancellationSource owner{core::RuntimeGeneration::from_value(7)};
    runtime::RuntimeActionRequest request;
    request.name=runtime::RuntimeActionName::wait_here;
    request.actor={0x1A4D7,"Fallout4.esm","save:wait-proof"};
    request.action_id="wait:proof";request.cancellation=owner.token();
    request.deadline=core::SnapshotClock::now()+std::chrono::seconds{30};
    protocol_native::Action action;
    action.action_id=request.action_id;action.name="wait_here";action.capability="action.wait_here";
    action.actor={"0x0001A4D7","Fallout4.esm","save:wait-proof","Preston"};
    runtime::RuntimeWaitObservation proof{owner.token().generation(),request.actor,request.action_id,request.name,true,false,0x05000900,true};
    const auto wire=json::parse(client::verified_wait_result(action,request,proof));
    require(protocol_native::text(wire,"schema")=="synth.action.wait.result.v1","wait proof schema lost");
    require(protocol_native::required(wire,"owned_hold").as_bool(),"verified wait did not retain physical ownership");
    const auto rejects=[&](runtime::RuntimeWaitObservation bad) {
        try{(void)client::verified_wait_result(action,request,bad);return false;}
        catch(const std::invalid_argument&){return true;}
    };
    auto bad=proof;bad.owned_hold=false;require(rejects(bad),"queued/unowned wait became success");
    bad=proof;bad.owned_package=0;require(rejects(bad),"missing package became success");
    bad=proof;bad.stationary=false;require(rejects(bad),"moving NPC became successful wait");
    bad=proof;bad.actor.form_id=0x1CA7D;require(rejects(bad),"another NPC's observation became success");
    bad=proof;bad.actor.playthrough_id="save:other";require(rejects(bad),"another save's observation became success");
    bad=proof;bad.action_id="wait:other";require(rejects(bad),"another action's receipt became success");
    bad=proof;bad.generation=core::RuntimeGeneration::from_value(8);require(rejects(bad),"another runtime generation became success");
    request.name=runtime::RuntimeActionName::release_wait;
    action.name="release_wait";action.capability="action.release_wait";
    proof.name=request.name;proof.owned_hold=false;proof.restrained=false;proof.owned_package=0;proof.stationary=false;
    require(!protocol_native::required(json::parse(client::verified_wait_result(action,request,proof)),"owned_hold").as_bool(),
            "verified release retained hold");
    proof.restrained=true;
    require(protocol_native::required(json::parse(client::verified_wait_result(action,request,proof)),"restrained").as_bool(),
            "foreign restraint must remain explicit after owned package release");
    protocol_native::ActorState state;
    state.actor=action.actor;state.base_form_id="0x0001A4D7";state.base_origin_plugin="Fallout4.esm";
    state.alive=true;state.level=1;state.life_state="alive";state.wait_held=true;
    require(protocol_native::required(protocol_native::actor_state_value(state),"wait_held").as_bool(),"current owned wait lost");
    state.wait_held=false;
    require(!protocol_native::required(protocol_native::actor_state_value(state),"wait_held").as_bool(),"observed release became unknown");
    state.wait_held.reset();require(!protocol_native::actor_state_value(state).find("wait_held"),"unknown wait state became false");
    state.wait_held=true;state.alive=false;
    bool invalid{};try{(void)protocol_native::actor_state_value(state);}catch(const std::invalid_argument&){invalid=true;}
    require(invalid,"dead actor current wait accepted");
    state.wait_held=false;state.alive=true;
    protocol_native::EventContext context;
    context.protocol_version=2;context.runtime_variant="flat";context.generation=7;
    const protocol_native::Identity player{"0x00000014","Fallout4.esm","save:wait-proof","Player"};
    const auto encode=[&]{return protocol_native::encode_context(context,"save:wait-proof",1,player,action.actor,{action.actor},{state});};
    invalid=false;try{(void)encode();}catch(const std::invalid_argument&){invalid=true;}
    require(invalid,"unnegotiated wait state emitted");
    context.capabilities={"context.wait_state","dialogue.turn_ownership"};(void)encode();
    context.runtime_variant="vr";
    invalid=false;try{(void)encode();}catch(const std::invalid_argument&){invalid=true;}
    require(invalid,"flat wait state emitted in VR");
}
void enemy_awareness_tests() {
    using namespace synth;
    const core::CombatantIdentity owner{0x1A4D7,"Fallout4.esm","save:awareness","Preston","HumanRace"};
    const core::CombatantIdentity other{0x1CA7D,"Fallout4.esm",owner.playthrough_id,"Codsworth","HandyRace"};
    const core::CombatantIdentity mole{0x2377B6,"Fallout4.esm",owner.playthrough_id,"Mole Rat","MoleratRace"};
    const core::EnemyAwarenessSnapshot live{true,{{mole,350,true,false,true}},{},{}};
    const core::EnemyAwarenessSnapshot empty{true,{},{},{}};
    const core::EnemyAwarenessSnapshot corpse{true,{}, {mole},{}};
    const auto require=[](bool value,const char* detail){if(!value)throw std::runtime_error{detail};};
    require(core::valid_enemy_awareness(live,owner.form_id,owner.playthrough_id,true,false),"idle hostile rejected");
    core::EnemyAwarenessCache cache;
    require(cache.observe(owner,corpse,1,1000).recent.empty(),"unknown corpse established enemy identity");
    require(cache.observe(owner,live,1,2000).recent.empty(),"current enemy duplicated in recent");
    auto recalled=cache.observe(owner,empty,1,3500);
    require(recalled.recent.size()==1 && recalled.recent[0].observation=="seen_hostile" && recalled.recent[0].age_ms==1500,"recent encounter lost");
    require(cache.observe(other,empty,1,3600).recent.empty(),"another NPC inherited sighting");
    auto dead=cache.observe(owner,corpse,1,4000);
    require(dead.recent.size()==1 && dead.recent[0].observation=="seen_dead" && dead.recent[0].age_ms==0,"witnessed known corpse lost");
    require(cache.observe(owner,corpse,1,5000).recent[0].age_ms==1000,"corpse extended death timestamp");
    require(cache.observe(owner,empty,1,34001).recent.empty(),"expired encounter retained");
    (void)cache.observe(owner,live,1,35000);
    require(cache.observe(owner,empty,2,36000).recent.empty(),"generation inherited encounter");
    (void)cache.observe(owner,live,2,37000);cache.clear();
    require(cache.observe(owner,empty,2,38000).recent.empty(),"Stop retained encounter");
    (void)cache.observe(owner,live,2,39000);
    auto branch=owner;branch.playthrough_id="other:branch";
    require(cache.observe(branch,empty,2,40000).recent.empty(),"playthrough inherited encounter");
    (void)cache.observe(owner,live,2,41000);
    require(cache.observe(owner,empty,2,40000).recent.empty(),"backwards clock retained encounter");
    const auto counts=core::enemy_awareness_scan_counts({100,1,1,1});
    require(counts==std::array<std::size_t,4>{61,1,1,1},"bounded scan wasted populated tier budget");
    require(core::enemy_awareness_scan_counts({100,100,100,100})==std::array<std::size_t,4>{16,16,16,16},"bounded scan starved a process tier");
    require(core::enemy_awareness_scan_counts({0,2,0,3})==std::array<std::size_t,4>{0,2,0,3},"small tier scan exceeded population");
    {
        // Reproduce a follower's known native combat target outside the current process-list slice.
        // Discovery must offer it immediately, while admission remains the observer's responsibility.
        std::array<std::vector<std::uint32_t>,4> tiers;
        for (std::uint32_t i=1;i<=128;++i) tiers[0].push_back(i);
        tiers[1]={201,202,203,204};tiers[2]={301,302,303,304};tiers[3]={401,402,403,404};
        const std::array<std::size_t,4> sizes{128,4,4,4};
        const auto at=[&](std::size_t tier,std::size_t index){return tiers[tier][index];};
        const std::uint32_t native_target=120;
        std::vector<std::uint32_t> inspected,accepted;
        bool visible=true,hostile=true,same_scene=true,alive=true;
        const auto consider=[&](std::uint32_t handle) {
            inspected.push_back(handle);
            if (handle==native_target && visible && hostile && same_scene && alive) accepted.push_back(handle);
        };
        core::visit_enemy_awareness_candidates<std::uint32_t>({},sizes,0,at,consider);
        require(accepted.empty(),"regression fixture target was already in this rotating window");
        inspected.clear();
        const std::array<std::uint32_t,3> priority{native_target,native_target,0};
        core::visit_enemy_awareness_candidates<std::uint32_t>(priority,sizes,0,at,consider);
        require(inspected.front()==native_target && accepted==std::vector<std::uint32_t>{native_target},
            "native follower target was hidden behind a process-list rotation");
        require(inspected.size()<=64 && std::ranges::count(inspected,native_target)==1,
            "priority candidates duplicated or exceeded the combined inspection budget");
        require(std::ranges::find(inspected,201)!=inspected.end() &&
            std::ranges::find(inspected,301)!=inspected.end() && std::ranges::find(inspected,401)!=inspected.end(),
            "native target prioritization starved a populated process tier");
        for (auto* rejected : {&visible,&hostile,&same_scene,&alive}) {
            *rejected=false;inspected.clear();accepted.clear();
            core::visit_enemy_awareness_candidates<std::uint32_t>(priority,sizes,0,at,consider);
            require(accepted.empty(),"discovery candidates bypassed current observer admission");
            *rejected=true;
        }
        const std::array<std::uint32_t,10> excess_priority{501,502,503,504,505,506,507,508,509,510};
        inspected.clear();accepted.clear();
        core::visit_enemy_awareness_candidates<std::uint32_t>(excess_priority,{0,0,0,0},0,at,consider);
        require(inspected.size()==8,"priority discovery escaped its reserved inspection bound");
    }
    core::EnemyAwarenessSampler sampler;
    require(!sampler.due(1000,true,1),"unselected observer sampled");
    sampler.select(owner,1);require(sampler.due(1000,true,1).has_value(),"combat observation not sampled");
    require(!sampler.due(1999,true,1),"background scanned faster than one second");
    require(sampler.due(2000,false,1).has_value(),"postcombat observation not sampled");
    // The combat-positive check at1999 refreshes the window even though cadence suppresses that scan.
    require(sampler.due(11999,false,1).has_value(),"last postcombat boundary was not sampled");
    require(!sampler.due(12999,false,1),"background scan escaped postcombat window");
    sampler.clear();require(!sampler.due(13000,true,1),"Stop repopulated background evidence");
    sampler.select(owner,2);require(!sampler.due(14000,true,1),"foreign generation sampled");
    require(!sampler.owns(other,2) && sampler.owns(owner,2),"background owner fence lost");
    core::ActorSnapshot snapshot{owner.form_id,owner.display_name,{},owner.origin_plugin,owner.playthrough_id};
    require(snapshot.with_details_from(snapshot.with_enemy_awareness(live)).enemy_awareness().current.size()==1,"snapshot awareness enrichment lost");

    const protocol_native::Identity actor{"0x0001A4D7",owner.origin_plugin,owner.playthrough_id,owner.display_name};
    const protocol_native::Identity player{"0x00000014","Fallout4.esm",owner.playthrough_id,"Player"};
    protocol_native::EventContext envelope{"session:flat:awareness","context:1:1","turn:1:1","flat","test","1.11.240",1,
        {"context.enemy_awareness","context.combat_targets","dialogue.turn_ownership"}};
    envelope.protocol_version=2;
    protocol_native::ActorState state;state.actor=actor;state.alive=true;
    state.enemy_awareness=protocol_native::EnemyAwarenessState{{{{"0x002377B6","Fallout4.esm",owner.playthrough_id,"Mole Rat"},"MoleratRace",350,true,false,"visible"}}, {}};
    const auto encode=[&](const auto& event,const auto& observed) {
        return json::parse(protocol_native::encode_context(event,owner.playthrough_id,1,player,actor,{actor},{observed}));
    };
    const auto wire=encode(envelope,state);
    const auto& payload=protocol_native::required(wire,"payload");
    require(protocol_native::required(payload,"audience").as_array().size()==1,"aware enemy enrolled as audience");
    const auto& awareness=protocol_native::required(protocol_native::required(payload,"actor_states").as_array()[0],"enemy_awareness");
    require(protocol_native::required(awareness,"current").as_array().size()==1,"visible idle enemy not encoded");
    for(int bad=0;bad<20;++bad) {
        auto context=envelope;auto observed=state;auto& item=observed.enemy_awareness->current[0];
        if(bad==0)context.capabilities.clear();
        if(bad==1)context.runtime_variant="vr";
        if(bad==2)context.protocol_version=1;
        if(bad==3)observed.alive=false;
        if(bad==4)observed.disabled=true;
        if(bad==5)item.actor=actor;
        if(bad==6)item.actor=player;
        if(bad==7)item.actor.playthrough_id="foreign";
        if(bad==8)item.actor.display_name.clear();
        if(bad==9)item.distance=2001;
        if(bad==10)item.hostile=false;
        if(bad==11)item.line_of_sight="unknown";
        if(bad==12)observed.enemy_awareness->current.push_back(item);
        if(bad==13)observed.enemy_awareness->current.assign(9,protocol_native::VisibleEnemyState{item});
        if(bad==14)observed.enemy_awareness->recent.push_back({item.actor,item.race,"seen_hostile",0});
        if(bad==15) { observed.enemy_awareness->recent.push_back({item.actor,item.race,"killed",0});observed.enemy_awareness->current.clear(); }
        if(bad==16) { observed.enemy_awareness->recent.push_back({item.actor,item.race,"seen_dead",30001});observed.enemy_awareness->current.clear(); }
        if(bad==17)item.actor.form_id="0x00000000";
        if(bad==18) {observed.enemy_awareness->current.clear();observed.alive=false;}
        if(bad==19) {observed.enemy_awareness->current.clear();observed.actor=player;}
        bool refused=false;try{(void)encode(context,observed);}catch(const std::invalid_argument&){refused=true;}
        require(refused,("invalid enemy awareness accepted: "+std::to_string(bad)).c_str());
    }
    state.enemy_awareness->recent.push_back({state.enemy_awareness->current[0].actor,"MoleratRace","seen_dead",30000});
    state.enemy_awareness->current.clear();(void)encode(envelope,state);
}

// First-observed vanilla dialogue: mirrored wire shape, negotiated only, and the speaker is never a witness.
void observed_dialogue_tests(const std::string& root) {
    using namespace synth;
    const auto require=[](bool value,const char* message){if(!value)throw std::runtime_error{message};};
    std::ifstream in{root+"/../protocol/v2/fixtures/valid/context-observed-dialogue.json"};
    const auto fixture=json::parse(std::string{std::istreambuf_iterator<char>{in},{}});
    const core::WitnessIdentity piper{0x2F1E,"Fallout4.esm","save-001","Piper"},preston{0x1A4D7,"Fallout4.esm","save-001","Preston Garvey"};
    protocol_native::NativeDialogueObservation observed{{1,{piper,0xF1A2B,"Fallout4.esm","Diamond City's finest paper. Get it while it's hot."},
        {{0x1F2A3,0,"Fallout4.esm",""},true,4411,834000000123,{preston}}},35};
    protocol_native::EventContext context{"session-flat-001","request-context-dialogue-001","turn-context-dialogue-001","flat","0.1.0","1.11.240",7,
        {"context.observed_dialogue"},2,0};
    const protocol_native::Identity player{"0x00000014","Fallout4.esm","save-001","Sole Survivor"};
    require(json::write(protocol_native::observed_dialogue_value(observed,context,player))==
        json::write(protocol_native::required(protocol_native::required(fixture,"payload"),"observed_dialogue")),
        "observed dialogue does not match the mirrored fixture");
    const auto rejected=[&](protocol_native::NativeDialogueObservation value,protocol_native::EventContext owner){
        try{(void)protocol_native::observed_dialogue_value(value,owner,player);}catch(const std::invalid_argument&){return true;}
        return false;};
    auto unnegotiated=context;unnegotiated.capabilities.clear();
    auto vr=context;vr.runtime_variant="vr";
    auto speaker_witness=observed;speaker_witness.observation.witnesses.actors.push_back(piper);
    auto late=observed;late.observation.witnesses.actors.assign(9,preston);
    require(rejected(observed,unnegotiated) && rejected(observed,vr) && rejected(speaker_witness,context) && rejected(late,context),
        "unnegotiated, VR, speaker-as-witness or unbounded observation was encoded");
    const auto status=protocol_native::decode_line(R"({"schema":"synth.response.line.v2","protocol_version":2,"type":"status","line_id":"r:status","request_id":"r","turn_id":"t","generation":2,"game":"fo4","runtime_variant":"flat","payload":{"code":"init_accepted","observed_dialogue":true},"context_sequence":0})");
    require(std::get<protocol_native::Status>(status.payload).observed_dialogue,"observed_dialogue ACK lost");
}

// Reading events: the golden fixtures are the contract; unnegotiated, VR and oversized readings never encode.
void reading_event_tests(const std::string& root) {
    using namespace synth;
    const auto require=[](bool value,const char* message){if(!value)throw std::runtime_error{message};};
    const auto load=[&](const char* name){
        std::ifstream in{root+"/../protocol/v2/fixtures/valid/"+name};
        return json::parse(std::string{std::istreambuf_iterator<char>{in},{}});};
    protocol_native::EventContext context{"session-reading-001","request-reading-001","turn-reading-001","flat","0.1.0","1.11.240",7,
        {"context.reading_events"},2,0};
    const protocol_native::Identity player{"0x00000014","Fallout4.esm","save-001","Sole Survivor"};
    core::ReadingEvent note{1,core::ReadingKind::book,0x1F2A3,"Fallout4.esm","Grognak the Barbarian #5","The barbarian raised his axe.\nThe cave fell silent.",false,{}};
    require(json::write(protocol_native::reading_event_value({note,120},context,player))==
        json::write(protocol_native::required(protocol_native::required(load("context-reading-event.json"),"payload"),"reading_event")),
        "reading event does not match the mirrored fixture");
    core::ReadingEvent tape{1,core::ReadingKind::holotape,0x1F2A3,"Fallout4.esm","Holotape: Vault-Tec Orientation","",false,{}};
    require(json::write(protocol_native::reading_event_value({tape,120},context,player))==
        json::write(protocol_native::required(protocol_native::required(load("context-reading-event-holotape-title-only.json"),"payload"),"reading_event")),
        "title-only holotape does not match the mirrored fixture");
    const auto rejected=[&](protocol_native::NativeReadingEvent value,protocol_native::EventContext owner){
        try{(void)protocol_native::reading_event_value(value,owner,player);}catch(const std::invalid_argument&){return true;}
        return false;};
    auto unnegotiated=context;unnegotiated.capabilities.clear();
    auto vr=context;vr.runtime_variant="vr";
    auto v1=context;v1.protocol_version=1;
    auto unbounded=note;unbounded.text=std::string(4001,'x');
    auto markup=note;markup.text="<b>x</b>";
    require(rejected({note,0},unnegotiated) && rejected({note,0},vr) && rejected({note,0},v1) && rejected({unbounded,0},context) &&
        rejected({markup,0},context) && rejected({note,core::RuntimeGeneration::maximum_wire_value+1},context),
        "unnegotiated, VR, oversized or malformed reading was encoded");
    const auto status=protocol_native::decode_line(R"({"schema":"synth.response.line.v2","protocol_version":2,"type":"status","line_id":"r:status","request_id":"r","turn_id":"t","generation":2,"game":"fo4","runtime_variant":"flat","payload":{"code":"init_accepted","reading_events":true},"context_sequence":0})");
    require(std::get<protocol_native::Status>(status.payload).reading_events,"reading_events ACK lost");
    const auto plain=protocol_native::decode_line(R"({"schema":"synth.response.line.v2","protocol_version":2,"type":"status","line_id":"r:status","request_id":"r","turn_id":"t","generation":2,"game":"fo4","runtime_variant":"flat","payload":{"code":"init_accepted"},"context_sequence":0})");
    require(!std::get<protocol_native::Status>(plain.payload).reading_events,"reading_events granted without the server's flag");
}

// Native-turn receipts: exact owner encoding, first terminal outcome only, bounded copy-only outbox.
// Talking objects (narrator.object.v1): the encoded requests carry exactly the fixture identity, and state and status
// decode with their bindings; every missing grant or malformed identity is refused before anything is sent.
void talking_object_tests(const std::string& root) {
    using namespace synth;
    namespace pn=protocol_native;
    const auto require=[](bool value,const char* message){if(!value)throw std::runtime_error{message};};
    const auto read=[&](const char* name){std::ifstream in{root+"/../protocol/v2/fixtures/"+name};return std::string{std::istreambuf_iterator<char>{in},{}};};
    const auto line=[&](const char* name,std::size_t index){std::istringstream in{read(name)};std::string raw;for(std::size_t at=0;std::getline(in,raw);++at)if(at==index)return raw;return std::string{};};
    const auto same=[](const json::Value& left,const json::Value& right){return json::write(left)==json::write(right);};
    const auto ack=pn::decode_line(line("valid/response-init-narrator-object.ndjson",1));
    require(std::get<pn::Status>(ack.payload).narrator_object && std::get<pn::Status>(ack.payload).private_narrator,"narrator_object status lost");
    const auto state_line=pn::decode_line(line("valid/response-narrator-object-state.ndjson",1));
    const auto& state=std::get<pn::NarratorState>(state_line.payload);
    require(state.objects.size()==1 && state.object_definitions.size()==1 && state.available.empty(),"object state shape");
    const auto fixture_object=pn::NarratorObjectRef{std::string{"Fallout4.esm"},"0x000A1B2C","Fallout4.esm","0x000A1B2D"};
    require(state.objects[0].object==fixture_object && state.objects[0].definition_id==state.object_definitions[0].definition_id,"object binding lost");
    pn::EventContext context{"session:vr:fixture","narrator-bind-1","narrator-turn-1","vr","0.1.0","1.2.72",3,
        {"context.saved_anchor","dialogue.text","dialogue.turn_ownership","narrator.object.v1","narrator.private.v1"},2,7};
    const auto definition=std::string{"nd-0123456789abcdef0123456789abcdef"};
    const auto bind=json::parse(pn::encode_narrator_command(context,pn::NarratorAction::bind_object,definition,{},fixture_object));
    const auto expected_bind=json::parse(read("valid/narrator-command-bind-object.json"));
    require(same(pn::required(bind,"payload"),pn::required(expected_bind,"payload")),"bind_object payload differs from fixture");
    pn::NarratorTurn turn{pn::NarratorTurnKind::typed,definition,12,"Who left you running?",std::nullopt,fixture_object,"Wall Terminal"};
    const auto encoded=json::parse(pn::encode_narrator_turn(context,turn));
    require(same(pn::required(encoded,"payload"),pn::required(json::parse(read("valid/narrator-turn-object-typed.json")),"payload")),"object turn payload differs from fixture");
    const auto refused=[&](auto&& call){try{(void)call();}catch(const std::invalid_argument&){return true;}return false;};
    auto without=context;
    std::erase(without.capabilities,"narrator.object.v1");
    require(refused([&]{return pn::encode_narrator_turn(without,turn);}),"object turn without grant");
    require(refused([&]{return pn::encode_narrator_command(without,pn::NarratorAction::bind_object,definition,{},fixture_object);}),"bind without grant");
    auto scene=turn; scene.kind=pn::NarratorTurnKind::scene; scene.text.clear();
    require(refused([&]{return pn::encode_narrator_turn(context,scene);}),"object scene turn");
    auto blank=turn; blank.object_name=" \t ";
    require(pn::required(pn::required(json::parse(pn::encode_narrator_turn(context,blank)),"payload"),"object").is_object() &&
        !pn::required(json::parse(pn::encode_narrator_turn(context,blank)),"payload").find("object_name"),"blank object name is omitted");
    auto upper=turn; upper.object->ref_plugin="Foo.ESP"; upper.object->base_plugin="BASE.Esm";
    require(!refused([&]{return pn::encode_narrator_turn(context,upper);}),"upper-case plugin suffix");
    auto lower=turn; lower.object->ref_id="0x000a1b2c";
    require(refused([&]{return pn::encode_narrator_turn(context,lower);}),"lower-case object id");
    auto named=turn; named.object.reset();
    require(refused([&]{return pn::encode_narrator_turn(context,named);}),"object name without object");
    require(refused([&]{return pn::encode_narrator_command(context,pn::NarratorAction::bind_object,definition,{},std::nullopt);}),"bind without object");
    require(refused([&]{return pn::encode_narrator_command(context,pn::NarratorAction::state,{},{},fixture_object);}),"object on a state command");
    auto runtime=turn; runtime.object=pn::NarratorObjectRef{std::nullopt,"0xFF001234","Fallout4.esm","0x00014E3A"};
    require(json::write(pn::required(pn::required(json::parse(pn::encode_narrator_turn(context,runtime)),"payload"),"object")).find("\"ref_plugin\":null")!=std::string::npos,"runtime object keeps a null plugin");
    runtime.object->ref_plugin="Fallout4.esm";
    require(refused([&]{return pn::encode_narrator_turn(context,runtime);}),"plugin with a runtime id");

    // #710 Narrator update_profile command & optional dynamic_profile on narrator_state.
    pn::EventContext dyn_ctx{"session:flat:fixture","narrator-dyn-1","narrator-turn-dyn-1","flat","0.1.0","1.11.240",3,
        {"context.saved_anchor","dialogue.text","dialogue.turn_ownership","narrator.private.v1"},2,7};
    const auto upd = json::parse(pn::encode_narrator_command(dyn_ctx, pn::NarratorAction::update_profile));
    const auto& upd_payload = pn::required(upd, "payload");
    require(pn::text(upd_payload, "action") == "update_profile" && !upd_payload.find("definition_id"),
        "update_profile command payload");
    require(refused([&]{return pn::encode_narrator_command(dyn_ctx, pn::NarratorAction::update_profile, definition);}),
        "update_profile must reject definition_id");

    const auto dyn_line = pn::decode_line(
        R"({"schema":"synth.response.line.v2","protocol_version":2,"type":"narrator_state","line_id":"r:ns","request_id":"r","turn_id":"t","generation":3,"game":"fo4","runtime_variant":"flat","payload":{"state_id":14,"definitions":[],"transcript":[],"dynamic_profile":{"personality":"Dry and watchful.","style":"Short noir sentences.","goals":"Keep the Sole Survivor alive."}},"context_sequence":7})");
    const auto& dyn_state = std::get<pn::NarratorState>(dyn_line.payload);
    require(dyn_state.dynamic_profile.has_value() &&
        dyn_state.dynamic_profile->personality == "Dry and watchful." &&
        dyn_state.dynamic_profile->style == "Short noir sentences." &&
        dyn_state.dynamic_profile->goals == "Keep the Sole Survivor alive.",
        "dynamic_profile decode failed");
    const auto bad_dyn_extra = [&]{
        return pn::decode_line(
            R"({"schema":"synth.response.line.v2","protocol_version":2,"type":"narrator_state","line_id":"r:ns","request_id":"r","turn_id":"t","generation":3,"game":"fo4","runtime_variant":"flat","payload":{"state_id":14,"definitions":[],"transcript":[],"dynamic_profile":{"personality":"Ok","unknown":"nope"}},"context_sequence":7})");
    };
    require(refused(bad_dyn_extra), "dynamic_profile must reject unknown keys");
}

void native_turn_receipt_tests(const std::string& root) {
    using namespace synth;
    const auto require=[](bool value,const char* message){if(!value)throw std::runtime_error{message};};
    const auto read=[&](const char* name){std::ifstream in{root+"/../protocol/v2/fixtures/"+name};return std::string{std::istreambuf_iterator<char>{in},{}};};
    std::istringstream ack{read("valid/response-init-native-turn.ndjson")};
    std::string raw; std::vector<protocol_native::Line> lines;
    while(std::getline(ack,raw)) lines.push_back(protocol_native::decode_line(raw));
    require(lines.size()==3 && std::get<protocol_native::Status>(lines[1].payload).native_turn,"native_turn ACK lost");
    const auto fixture=json::parse(read("valid/speech-receipt.json"));
    const auto& expected=protocol_native::required(fixture,"payload");
    const auto& wire=protocol_native::required(expected,"character");
    const protocol_native::Identity character{protocol_native::text(wire,"form_id"),protocol_native::text(wire,"origin_plugin"),
        protocol_native::text(wire,"playthrough_id"),protocol_native::text(wire,"display_name")};
    protocol_native::EventContext context{"session:flat:fixture","receipt:2:1","turn-text-1","flat","0.1.0","1.10.163",2,
        {"dialogue.text","dialogue.turn_ownership","dialogue.native_turn"},2,7};
    protocol_native::SpeechReceipt receipt{"req-text-1","req-text-1:dialogue:1",character,protocol_native::SpeechReceiptOutcome::audio_completed};
    const auto encoded=json::parse(protocol_native::encode_speech_receipt(context,receipt));
    require(json::write(encoded)==json::write(fixture),"speech receipt does not match the mirrored fixture");
    // `/talk` is per-turn intent, never inferred from capability: unmarked text stays unmarked.
    protocol_native::EventContext text_context{"session:flat:fixture","req-text-1","turn-text-1","flat","0.1.0","1.10.163",2,
        {"dialogue.text","dialogue.turn_ownership","dialogue.native_turn"},2,7};
    const auto talk=json::parse(protocol_native::encode_input_text(text_context,"How is the settlement holding up?",{},
        protocol_native::TextIntent::conversation));
    require(json::write(talk)==json::write(json::parse(read("valid/input-text-native-turn.json"))),"conversation intent does not match fixture");
    require(protocol_native::encode_input_text(text_context,"Wait here").find("\"intent\"")==std::string::npos,"unmarked text gained intent");
    auto legacy_text=text_context; legacy_text.capabilities={"dialogue.text","dialogue.turn_ownership"};
    require([&]{try{(void)protocol_native::encode_input_text(legacy_text,"Hi",{},protocol_native::TextIntent::conversation);return false;}
        catch(const std::invalid_argument&){return true;}}(),"conversation intent encoded without native-turn capability");
    const auto rejects=[&](protocol_native::EventContext bad_context,protocol_native::SpeechReceipt bad){
        try{(void)protocol_native::encode_speech_receipt(bad_context,bad);return false;}catch(const std::invalid_argument&){return true;}};
    auto no_native=context; no_native.capabilities={"dialogue.text","dialogue.turn_ownership"};
    auto unbound=context; unbound.context_sequence=0;
    require(rejects(no_native,receipt) && rejects(unbound,receipt),"unnegotiated or unbound receipt encoded");
    for(const auto* line:{"req-other:dialogue:1","req-text-1:dialogue:0","req-text-1:dialogue:","req-text-1:status"}) {
        auto bad=receipt; bad.line_id=line; require(rejects(context,bad),"foreign line receipt encoded");
    }
    for(const auto* form:{"0xFF000802","0X0001A4D7","0x0x01A4D7","0x1A4D7"}) {
        auto bad=receipt; bad.character.form_id=form; require(rejects(context,bad),"non-placed character receipt encoded");
    }
    using presentation::DialogueDelivery;
    require(client::speech_receipt_outcome(DialogueDelivery::spoken,false)==protocol_native::SpeechReceiptOutcome::audio_completed,"spoken");
    require(client::speech_receipt_outcome(DialogueDelivery::discarded,true)==protocol_native::SpeechReceiptOutcome::interrupted,"interrupted");
    require(client::speech_receipt_outcome(DialogueDelivery::discarded,false)==protocol_native::SpeechReceiptOutcome::failed,"failed");
    // A caption shown for its whole reading window (text-only, failed or silent voice) is text_presented; one still
    // queued or reading, or cancelled, claims nothing.
    require(client::speech_receipt_outcome(DialogueDelivery::text_complete,false)==protocol_native::SpeechReceiptOutcome::text_presented,"shown text reported no receipt");
    require(!client::speech_receipt_outcome(DialogueDelivery::text_complete,true),"cancelled text claimed text_presented");
    require(!client::speech_receipt_outcome(DialogueDelivery::reading,false) && !client::speech_receipt_outcome(DialogueDelivery::pending,false) &&
        !client::speech_receipt_outcome(DialogueDelivery::playing,false),"unfinished caption claimed a receipt");
    // Receipts follow the explicit server marker only; a legacy typed line without it never owns one.
    std::istringstream native_lines{read("valid/response-native-turn.ndjson")};
    std::vector<bool> markers;
    while(std::getline(native_lines,raw)) if(auto line=protocol_native::decode_line(raw);std::holds_alternative<protocol_native::Dialogue>(line.payload))
        markers.push_back(std::get<protocol_native::Dialogue>(line.payload).native_turn);
    require(markers==std::vector<bool>{true,true},"native-turn marker lost");
    // Voice is optional: a turn whose lines carry no speech block decodes as text-only native lines.
    std::istringstream text_only_lines{read("valid/response-native-turn-text-only.ndjson")};
    int text_only_count{};
    while(std::getline(text_only_lines,raw)) if(auto line=protocol_native::decode_line(raw);std::holds_alternative<protocol_native::Dialogue>(line.payload)) {
        const auto& dialogue=std::get<protocol_native::Dialogue>(line.payload);
        require(dialogue.native_turn && !dialogue.speech && !dialogue.text.empty(),"text-only native line lost its text or gained speech");
        ++text_only_count;
    }
    require(text_only_count==2,"text-only native turn lost a line");
    // The presented receipt fixture is exactly what the client encodes for a fully shown text-only line.
    auto presented=receipt; presented.line_id="req-text-1:dialogue:2"; presented.outcome=protocol_native::SpeechReceiptOutcome::text_presented;
    const auto presented_fixture=json::parse(read("valid/speech-receipt-text-presented.json"));
    auto presented_context=context; presented_context.request_id="receipt:2:2";
    require(json::write(json::parse(protocol_native::encode_speech_receipt(presented_context,presented)))==json::write(presented_fixture),"text_presented receipt differs from its fixture");
    auto legacy=read("valid/response-native-turn.ndjson");
    legacy=legacy.substr(legacy.find(10)+1); legacy=legacy.substr(0,legacy.find(10));
    const auto marker=legacy.find(",\"native_turn\":true");
    const auto unmarked=legacy.substr(0,marker)+legacy.substr(marker+19);
    require(!std::get<protocol_native::Dialogue>(protocol_native::decode_line(unmarked).payload).native_turn,"legacy line claimed a receipt");
    auto falsy=unmarked; falsy.replace(falsy.find("\"text\":"),0,"\"native_turn\":false,");
    require([&]{try{(void)protocol_native::decode_line(falsy);return false;}catch(const std::invalid_argument&){return true;}}(),"false marker accepted");
    auto outbox=std::make_shared<client::SpeechReceiptOutbox>(2);
    core::CancellationSource owner{core::RuntimeGeneration::from_value(2)};
    int reports{};
    presentation::DialogueCaption caption{.generation=2,.cancellation=owner.token(),
        .on_terminal=[&](DialogueDelivery terminal,bool cancelled){
            ++reports;
            if(auto outcome=client::speech_receipt_outcome(terminal,cancelled))
                (void)outbox->push({2,7,"turn-text-1",{receipt.dialogue_request_id,receipt.line_id,character,*outcome}});
        }};
    caption.mark_delivery(DialogueDelivery::playing);
    caption.mark_delivery(DialogueDelivery::spoken);
    caption.mark_delivery(DialogueDelivery::discarded);
    require(reports==1,"a later terminal outcome replaced the first");
    require(outbox->push({1,7,"old",receipt}) && !outbox->push({2,7,"overflow",receipt}),"outbox is unbounded");
    // The drain lease belongs to the queued task: expiry or cancellation before start releases it.
    {
        tasks::TaskLanes::Deadline now{};
        tasks::TaskLanes lanes{{tasks::LaneConfig{"network",2,1,1}},0,[&]{return now;}};
        auto lease=client::SpeechReceiptOutbox::try_begin_drain(outbox);
        require(lease && !client::SpeechReceiptOutbox::try_begin_drain(outbox),"receipt drain is not single-flight");
        int ran{};
        require(lanes.try_submit("network",tasks::TaskClass::background,now+std::chrono::seconds{1},owner.token(),
            [&ran,lease=std::move(lease)](const auto&){++ran;})==tasks::SubmitResult::accepted,"receipt task rejected");
        now+=std::chrono::seconds{2};
        (void)lanes.run_until_idle();
        require(ran==0,"expired receipt task ran");
        lease=client::SpeechReceiptOutbox::try_begin_drain(outbox);
        require(static_cast<bool>(lease),"expired receipt task latched the drain");
        core::CancellationSource turn{core::RuntimeGeneration::from_value(2)};
        require(lanes.try_submit("network",tasks::TaskClass::background,now+std::chrono::seconds{5},turn.token(),
            [lease=std::move(lease)](const auto&){})==tasks::SubmitResult::accepted,"receipt task rejected");
        turn.cancel();
        require(lanes.discard_cancelled()==1 && client::SpeechReceiptOutbox::try_begin_drain(outbox),"cancelled receipt task latched the drain");
    }
    const auto taken=outbox->take(2);
    require(taken.size()==1 && taken.front().receipt.outcome==protocol_native::SpeechReceiptOutcome::audio_completed
        && outbox->dropped()==2 && outbox->take(2).empty(),"stale or overflow receipts survived");
    // Ordinary delivery receipts: a separate ACK, an explicit per-line marker and the same receipt encoder.
    std::istringstream ordinary_ack{read("valid/response-init-delivery-receipts.ndjson")};
    lines.clear();
    while(std::getline(ordinary_ack,raw)) lines.push_back(protocol_native::decode_line(raw));
    const auto& granted=std::get<protocol_native::Status>(lines[1].payload);
    require(lines.size()==3 && granted.delivery_receipts && !granted.native_turn,"delivery_receipts ACK lost or implied native_turn");
    const auto ordinary_fixture=json::parse(read("valid/speech-receipt-ordinary.json"));
    protocol_native::EventContext ordinary_context{"session:flat:fixture","receipt:2:3","turn-text-2","flat","0.1.0","1.10.163",2,
        {"dialogue.text","dialogue.turn_ownership","dialogue.delivery_receipts"},2,7};
    protocol_native::SpeechReceipt ordinary{"req-text-2","req-text-2:dialogue:1",character,protocol_native::SpeechReceiptOutcome::audio_completed};
    require(json::write(json::parse(protocol_native::encode_speech_receipt(ordinary_context,ordinary)))==json::write(ordinary_fixture),
        "ordinary speech receipt does not match the mirrored fixture");
    auto unowned=ordinary_context; unowned.capabilities={"dialogue.text","dialogue.delivery_receipts"};
    require(rejects(unowned,ordinary),"ordinary receipt encoded without turn ownership");
    require(protocol_native::encode_input_text(ordinary_context,"Hi").find("\"intent\"")==std::string::npos,
        "delivery receipts selected the native route");
    std::istringstream marked{read("valid/response-delivery-receipts.ndjson")};
    std::vector<protocol_native::Line> dialogue_lines;
    while(std::getline(marked,raw)) if(auto line=protocol_native::decode_line(raw);std::holds_alternative<protocol_native::Dialogue>(line.payload))
        dialogue_lines.push_back(line);
    require(dialogue_lines.size()==2,"marked fixture lines lost");
    const auto player=protocol_native::Identity{"0x00000014","Fallout4.esm","save-1","Nora"};
    const auto& first_line=dialogue_lines.front();
    const auto& spoken=std::get<protocol_native::Dialogue>(first_line.payload);
    require(spoken.receipt_required && !spoken.native_turn,"receipt_required marker lost");
    require(static_cast<bool>(client::ordinary_speech_receipt_hook(outbox,first_line,spoken,player,true))
        && !client::ordinary_speech_receipt_hook(outbox,first_line,spoken,player,false)
        && !client::speech_receipt_hook(outbox,first_line,spoken,true),"ordinary hook not bound to the marker and its own negotiation");
    // An enrolled ordinary line whose speech fails keeps its caption timer out of history: a shown caption sends no
    // text_presented, while completed audio and an interruption still report (only /talk lines may report presented).
    {
        const auto ordinary_outbox=std::make_shared<client::SpeechReceiptOutbox>();
        const auto report=[&](presentation::DialogueDelivery terminal,bool cancelled) {
            auto hook=client::ordinary_speech_receipt_hook(ordinary_outbox,first_line,spoken,player,true);
            hook(terminal,cancelled);
            return ordinary_outbox->take(first_line.generation);
        };
        require(report(presentation::DialogueDelivery::text_complete,false).empty(),"ordinary caption timer sent text_presented");
        const auto done=report(presentation::DialogueDelivery::spoken,false);
        require(done.size()==1 && done.front().receipt.outcome==protocol_native::SpeechReceiptOutcome::audio_completed,"ordinary audio receipt lost");
        const auto cut=report(presentation::DialogueDelivery::discarded,true);
        require(cut.size()==1 && cut.front().receipt.outcome==protocol_native::SpeechReceiptOutcome::interrupted,"ordinary interrupted receipt lost");
    }
    const auto& text_line=dialogue_lines.back();
    const auto& text_only=std::get<protocol_native::Dialogue>(text_line.payload);
    require(!text_only.receipt_required && !text_only.speech
        && !client::ordinary_speech_receipt_hook(outbox,text_line,text_only,player,true),"text-only fixture owned a receipt");
    require(std::get<protocol_native::Dialogue>(first_line.payload).speech->utterance_id!=first_line.line_id,
        "fixture must keep speech utterance distinct from the line");
    // An unmarked ordinary line, or the captured player speaking (a generated player line), never owns a receipt.
    auto plain=std::get<protocol_native::Dialogue>(first_line.payload); plain.receipt_required=false;
    auto as_player=std::get<protocol_native::Dialogue>(first_line.payload);
    as_player.speaker=protocol_native::Identity{"0x00000014","FALLOUT4.ESM","save-1","Nora"};
    require(!client::ordinary_speech_receipt_hook(outbox,first_line,plain,player,true)
        && !client::ordinary_speech_receipt_hook(outbox,first_line,as_player,player,true),"unmarked or player line owned a receipt");
    auto marked_raw=read("valid/response-delivery-receipts.ndjson");
    marked_raw=marked_raw.substr(marked_raw.find(10)+1); marked_raw=marked_raw.substr(0,marked_raw.find(10));
    const auto marker_at=marked_raw.find("\"receipt_required\":true");
    const auto bad_marker=[&](std::string value){try{(void)protocol_native::decode_line(value);return false;}catch(const std::invalid_argument&){return true;}};
    auto falsy_marker=marked_raw; falsy_marker.replace(marker_at,23,"\"receipt_required\":false");
    auto both_markers=marked_raw; both_markers.replace(marker_at,23,"\"receipt_required\":true,\"native_turn\":true");
    auto unbound_marker=marked_raw; unbound_marker.replace(unbound_marker.rfind("\"context_sequence\":7"),20,"\"context_sequence\":0");
    require(bad_marker(falsy_marker) && bad_marker(both_markers) && bad_marker(unbound_marker),"invalid receipt marker accepted");
    // Only an exchanged outcome settles a gated parent; a retired generation never answers for its replacement.
    client::PendingSpeechReceipt settled_value{2,7,"turn-text-2",ordinary};
    require(!outbox->settled(2,"req-text-2","req-text-2:dialogue:1"),"unsent receipt already settled");
    outbox->settle(settled_value,true);
    require(outbox->settled(2,"req-text-2","req-text-2:dialogue:1")==true && !outbox->settled(3,"req-text-2","req-text-2:dialogue:1"),
        "settled outcome not generation scoped");
}
}

// dialogue.conversation: ids, echo, the cancel scope and the skipped outcome, against the mirrored fixtures.
void conversation_tests(const std::string& root) {
    using namespace synth;
    const auto require=[](bool value,const char* message){if(!value)throw std::runtime_error{message};};
    const auto read=[&](const char* name){std::ifstream in{root+"/../protocol/v2/fixtures/"+name};return std::string{std::istreambuf_iterator<char>{in},{}};};
    const std::string id="3f6c1d52-8a74-4b1e-9c3a-5d2e7f0a9b11";
    const std::vector<std::string> caps{"dialogue.text","dialogue.turn_ownership","dialogue.delivery_receipts","dialogue.conversation"};
    protocol_native::EventContext context{"session:flat:fixture","req-text-3","turn-text-3","flat","0.1.0","1.10.163",2,caps,2,7,id};
    require(json::write(json::parse(protocol_native::encode_input_text(context,"Any word from the Minutemen?")))
        ==json::write(json::parse(read("valid/input-text-conversation.json"))),"conversation input_text does not match the mirrored fixture");
    // No id, no field: a session without the acknowledgement keeps the released payloads byte for byte.
    auto none=context; none.conversation_id.clear();
    require(protocol_native::encode_input_text(none,"Hi").find("conversation_id")==std::string::npos,"conversation id sent unprompted");
    auto uncapable=context; uncapable.capabilities={"dialogue.text","dialogue.turn_ownership"};
    bool refused=false;
    try{(void)protocol_native::encode_input_text(uncapable,"Hi");}catch(const std::invalid_argument&){refused=true;}
    require(refused,"conversation id encoded without the capability");
    auto bad=context; bad.conversation_id="NOT-A-UUID"; refused=false;
    try{(void)protocol_native::encode_input_text(bad,"Hi");}catch(const std::invalid_argument&){refused=true;}
    require(refused,"malformed conversation id encoded");
    const protocol_native::Identity jun{"0x0001A4D7","Fallout4.esm","save-1","Jun"};
    auto trigger_context=context; trigger_context.request_id="req-trigger-4";
    require(json::write(json::parse(protocol_native::encode_trigger(trigger_context,"bored",jun)))
        ==json::write(json::parse(read("valid/trigger-ambient-conversation.json"))),"ambient trigger does not carry the conversation");
    // The explicit cancel names its scope, the conversation and why.
    protocol_native::EventContext cancel_context{"session:flat:fixture","req-cancel-3","turn-cancel-3","flat","0.1.0","1.10.163",2,caps,2,0};
    require(json::write(json::parse(protocol_native::encode_conversation_cancel(cancel_context,id,protocol_native::ConversationCancelReason::player_cancel)))
        ==json::write(json::parse(read("valid/cancel-conversation.json"))),"conversation cancel does not match the mirrored fixture");
    refused=false;
    try{(void)protocol_native::encode_conversation_cancel(cancel_context,"nope",protocol_native::ConversationCancelReason::player_cancel);}
    catch(const std::invalid_argument&){refused=true;}
    require(refused,"cancel of a malformed conversation encoded");
    // The skipped outcome is only ever sent to a server that acknowledged it; otherwise it is the released interrupted.
    const protocol_native::Identity character{"0x0001A4D7","Fallout4.esm","save-1","Jun"};
    protocol_native::EventContext receipt_context{"session:flat:fixture","receipt:2:5","turn-text-3","flat","0.1.0","1.10.163",2,caps,2,7};
    const protocol_native::SpeechReceipt skipped{"req-text-3","req-text-3:dialogue:2",character,protocol_native::SpeechReceiptOutcome::skipped};
    require(json::write(json::parse(protocol_native::encode_speech_receipt(receipt_context,skipped)))
        ==json::write(json::parse(read("valid/speech-receipt-skipped.json"))),"skipped receipt does not match the mirrored fixture");
    receipt_context.capabilities={"dialogue.text","dialogue.turn_ownership","dialogue.delivery_receipts"};
    require(protocol_native::encode_speech_receipt(receipt_context,skipped).find("\"outcome\":\"interrupted\"")!=std::string::npos,
        "skipped reached a server that did not acknowledge it");
    // A line cut off after it started is interrupted; one that never started is skipped; the reading timer proves nothing.
    using presentation::DialogueDelivery;
    require(client::speech_receipt_outcome(DialogueDelivery::skipped,true)==protocol_native::SpeechReceiptOutcome::skipped,"skipped cancelled");
    require(client::speech_receipt_outcome(DialogueDelivery::skipped,false)==protocol_native::SpeechReceiptOutcome::failed,"skipped uncancelled");
    require(client::speech_receipt_outcome(DialogueDelivery::discarded,true)==protocol_native::SpeechReceiptOutcome::interrupted,"started line cut off");
    // The caption itself reports which: a queued line discarded by a cancel never played (skipped); one cut mid-play is
    // reported discarded (interrupted). The state it stores stays discarded either way.
    {
        core::CancellationSource turn{core::RuntimeGeneration::from_value(2)};
        std::vector<DialogueDelivery> reported;
        const auto caption=[&]{return presentation::DialogueCaption{.generation=2,.cancellation=turn.token(),
            .on_terminal=[&](DialogueDelivery terminal,bool){reported.push_back(terminal);}};};
        const auto queued=caption();
        queued.mark_delivery(DialogueDelivery::discarded);
        const auto started=caption();
        started.mark_delivery(DialogueDelivery::playing);
        started.mark_delivery(DialogueDelivery::discarded);
        const auto read_cut=caption();
        read_cut.mark_delivery(DialogueDelivery::reading);
        read_cut.mark_delivery(DialogueDelivery::discarded);
        require(reported==std::vector<DialogueDelivery>{DialogueDelivery::skipped,DialogueDelivery::discarded,DialogueDelivery::discarded},
            "skipped and interrupted are not told apart");
        require(queued.delivery->load()==DialogueDelivery::discarded,"skipped changed the stored delivery state");
    }
    // The server echoes the conversation on response_start only; the init ACK carries the grant.
    std::istringstream echoed{read("valid/response-conversation.ndjson")}; std::string raw;
    std::getline(echoed,raw);
    const auto start=protocol_native::decode_line(raw);
    require(std::get<protocol_native::Start>(start.payload).conversation_id==id,"conversation echo lost");
    std::istringstream ack{read("valid/response-init-conversation.ndjson")}; std::vector<protocol_native::Line> lines;
    while(std::getline(ack,raw)) lines.push_back(protocol_native::decode_line(raw));
    require(lines.size()==3 && std::get<protocol_native::Status>(lines[1].payload).conversation,"conversation ACK lost");
    require(std::get<protocol_native::Start>(lines[0].payload).conversation_id.empty(),"ack start carried a conversation");
    std::istringstream unrelated{read("valid/response-init-delivery-receipts.ndjson")}; lines.clear();
    while(std::getline(unrelated,raw)) lines.push_back(protocol_native::decode_line(raw));
    require(!std::get<protocol_native::Status>(lines[1].payload).conversation,"conversation implied by delivery receipts");
    std::istringstream invalid{read("invalid/response-start-bad-conversation.ndjson")}; std::getline(invalid,raw); refused=false;
    try{(void)protocol_native::decode_line(raw);}catch(const std::invalid_argument&){refused=true;}
    require(refused,"malformed conversation echo accepted");
    // The sender's own id is what a response must echo; a cancel never expects one.
    require(protocol_native::carrier_conversation_id(protocol_native::encode_input_text(context,"Hi"))==id,"carrier id not recovered");
    require(protocol_native::carrier_conversation_id(protocol_native::encode_conversation_cancel(cancel_context,id,protocol_native::ConversationCancelReason::player_cancel)).empty(),
        "a cancel expected an echo");
    require(protocol_native::carrier_conversation_id(protocol_native::encode_input_text(none,"Hi")).empty(),"absent id expected an echo");
}

// Optional wake-up channel (notify.wake): the init status carries the port only when the server runs the channel; an
// older server sends no key, and a malformed or out-of-range value is refused rather than guessed.
void notify_wake_tests() {
    using namespace synth;
    const auto require=[](bool value,const char* message){if(!value)throw std::runtime_error{message};};
    const auto status_line = [](const char* payload) {
        return std::string{R"({"schema":"synth.response.line.v2","protocol_version":2,"type":"status","line_id":"r:status","request_id":"r","turn_id":"t","generation":2,"game":"fo4","runtime_variant":"flat","payload":)"} + payload + R"(,"context_sequence":0})";
    };
    const auto granted = protocol_native::decode_line(status_line(R"({"code":"init_accepted","notify_wake":{"port":8111}})"));
    require(std::get<protocol_native::Status>(granted.payload).notify_wake_port == 8111, "notify_wake port lost");
    const auto older = protocol_native::decode_line(status_line(R"({"code":"init_accepted"})"));
    require(std::get<protocol_native::Status>(older.payload).notify_wake_port == 0, "wake-up port invented for a server that sent none");
    const auto refused = [&](const char* payload) {
        try { (void)protocol_native::decode_line(status_line(payload)); } catch (const std::invalid_argument&) { return true; }
        return false;
    };
    require(refused(R"({"code":"init_accepted","notify_wake":{"port":80}})") &&
            refused(R"({"code":"init_accepted","notify_wake":{"port":70000}})") &&
            refused(R"({"code":"init_accepted","notify_wake":{}})") &&
            refused(R"({"code":"init_accepted","notify_wake":{"port":8111,"host":"x"}})") &&
            refused(R"({"code":"init_accepted","notify_wake":true})"),
        "malformed notify_wake accepted");
    // Game RPC (rpc.game): the init status may carry the session token beside notify_wake; only a 64 hex token is accepted.
    const auto token = std::string(64, 'a');
    const auto rpc = protocol_native::decode_line(status_line((std::string{R"({"code":"init_accepted","notify_wake":{"port":8111},"rpc_game":{"token":")"} + token + R"("}})").c_str()));
    require(std::get<protocol_native::Status>(rpc.payload).rpc_game_token == token, "rpc_game token lost");
    require(std::get<protocol_native::Status>(older.payload).rpc_game_token.empty(), "rpc token invented for a server that sent none");
    require(refused(R"({"code":"init_accepted","rpc_game":{"token":"abc"}})") &&
            refused(R"({"code":"init_accepted","rpc_game":{}})") &&
            refused(R"({"code":"init_accepted","rpc_game":true})") &&
            refused((std::string{R"({"code":"init_accepted","rpc_game":{"token":")"} + token + R"(","extra":1}})").c_str()),
        "malformed rpc_game accepted");
}

// Readable notes: exact closed payloads, flat-only negotiated bound contexts, and the strict init grant flag.
void readable_note_codec_tests() {
    using namespace synth;
    const auto rejected=[](auto encode){try{(void)encode();return false;}catch(const std::invalid_argument&){return true;}};
    const auto undecodable=[](auto decode){try{(void)decode();return false;}catch(const std::exception&){return true;}};
    protocol_native::EventContext context{"session:flat:notes","note-read:1","note-turn:1","flat","0.1.0","1.11.240",3,
        {"note.read.v1","note.share.v1","context.saved_anchor","context.loaded_plugins"},2,9};
    const auto read=json::parse(protocol_native::encode_note_read(context,{0x0001A4D7,"Dear Piper,\nMeet me at Sanctuary."}));
    if(protocol_native::text(read,"type")!="note_read" || protocol_native::integer(read,"context_sequence")!=9 ||
       json::write(protocol_native::required(read,"payload"))!=R"({"book":{"form_id":"0x0001A4D7"},"body":"Dear Piper,\nMeet me at Sanctuary."})")
        throw std::runtime_error{"note read encoding"};
    if(json::write(protocol_native::required(json::parse(protocol_native::encode_note_read(context,{0xFE001801,"Light"})),"payload"))
       !=R"({"book":{"form_id":"0xFE001801"},"body":"Light"})") throw std::runtime_error{"light note form encoding"};
    for(const auto form:{0U,0xFF000802U,0x01000000U,0xFE001000U})
        if(!rejected([&]{return protocol_native::encode_note_read(context,{form,"Body"});})) throw std::runtime_error{"invalid note form encoded"};
    for(const auto& body:{std::string{},std::string{" \t\r\n"},std::string(16*1024+1,'a'),std::string{"bad\xC3"},std::string{"nul\0x",5}})
        if(!rejected([&]{return protocol_native::encode_note_read(context,{0x0001A4D7,body});})) throw std::runtime_error{"invalid note body encoded"};
    if(rejected([&]{return protocol_native::encode_note_read(context,{0x0001A4D7,std::string(16*1024,'a')});}))
        throw std::runtime_error{"bounded note body refused"};
    const auto share=json::parse(protocol_native::encode_note_share(context,"WHISPER"));
    if(protocol_native::text(share,"type")!="note_share" || json::write(protocol_native::required(share,"payload"))!=R"({"mode":"WHISPER"})")
        throw std::runtime_error{"note share encoding"};
    for(const auto* mode:{"SHOUT","NARRATOR","EVERYONE","INJECTION_LOG","standard",""})
        if(!rejected([&]{return protocol_native::encode_note_share(context,mode);})) throw std::runtime_error{"broadcast or unknown share mode encoded"};
    auto vr=context; vr.runtime_variant="vr";
    auto unbound=context; unbound.context_sequence=0;
    auto no_anchor=context; no_anchor.capabilities={"note.read.v1","note.share.v1","context.loaded_plugins"};
    auto no_manifest=context; no_manifest.capabilities={"note.read.v1","note.share.v1","context.saved_anchor"};
    auto read_only=context; read_only.capabilities={"note.read.v1","context.saved_anchor","context.loaded_plugins"};
    for(const auto& bad:{vr,unbound,no_anchor,no_manifest})
        if(!rejected([&]{return protocol_native::encode_note_read(bad,{0x0001A4D7,"Body"});})) throw std::runtime_error{"unbound or VR note read encoded"};
    if(rejected([&]{return protocol_native::encode_note_read(read_only,{0x0001A4D7,"Body"});}) ||
       !rejected([&]{return protocol_native::encode_note_share(read_only,"STANDARD");})) throw std::runtime_error{"share capability boundary"};
    const auto status=[](std::string payload,int version=2){
        return protocol_native::decode_line(R"({"schema":"synth.response.line.v)"+std::to_string(version)+R"(","protocol_version":)"+
            std::to_string(version)+R"(,"type":"status","line_id":"status","request_id":"init:1","turn_id":"turn:init:1","generation":1,"game":"fo4","runtime_variant":"flat","payload":)"+
            payload+(version==2?R"(,"context_sequence":0})":"}"));
    };
    if(!std::get<protocol_native::Status>(status(R"({"code":"init_accepted","readable_notes":true})").payload).readable_notes ||
       std::get<protocol_native::Status>(status(R"({"code":"init_accepted"})").payload).readable_notes)
        throw std::runtime_error{"readable notes grant decoding"};
    for(const auto& bad:{std::string{R"({"code":"init_accepted","readable_notes":"true"})"},std::string{R"({"code":"init_accepted","readable_note":true})"}})
        if(!undecodable([&]{return status(bad);})) throw std::runtime_error{"malformed readable notes grant accepted"};
    if(!undecodable([&]{return status(R"({"code":"init_accepted","readable_notes":true})",1);})) throw std::runtime_error{"v1 readable notes grant accepted"};
}

// Object NPCs (npc.object.v1): optional private flag & Fallout 4 voice_id on register, optional private on registered/listed,
// and private_object turn suppression of conversation_id & rechat_roster.
void object_npc_private_voice_codec_tests(const std::string& root) {
    using namespace synth;
    const auto require = [](bool value, const char* message) { if (!value) throw std::runtime_error{message}; };
    const auto read = [&](const char* name) {
        std::ifstream in{root + "/../protocol/v2/fixtures/" + name};
        return std::string{std::istreambuf_iterator<char>{in}, {}};
    };
    protocol_native::EventContext reg_ctx{"session:flat:objectnpc", "npc-add-private-1", "turn-npc-add-private-1", "flat",
        "0.1.0", "1.11.240", 2, {"dialogue.text", "npc.object.v1"}, 2, 0};
    const protocol_native::Identity skull{"0x0001F2A4", "Fallout4.esm", "playthrough-objectnpc", "Whispering Skull"};
    const protocol_native::NarratorObjectRef binding{"Fallout4.esm", "0x0001F2A4", "Fallout4.esm", "0x00059B02"};
    const auto encoded = protocol_native::encode_npc_add_register(reg_ctx, "playthrough-objectnpc", skull, binding,
        "Only you can hear its voice.", true, "maleboston");
    require(json::write(json::parse(encoded)) == json::write(json::parse(read("valid/npc-add-register-private.json"))),
        "private npc_add register does not match mirrored fixture");

    // Malformed voice_id is rejected at encode time.
    for (const std::string& bad_voice : {std::string{"bad voice"}, std::string{"../escape"}, std::string{"a\nb"}, std::string(129, 'a')}) {
        bool rejected = false;
        try { (void)protocol_native::encode_npc_add_register(reg_ctx, "playthrough-objectnpc", skull, binding, "", true, bad_voice); }
        catch (const std::invalid_argument&) { rejected = true; }
        require(rejected, "malformed voice_id accepted by encode_npc_add_register");
    }

    // Decode registered-private response and verify is_private == true.
    {
        std::istringstream in{read("valid/response-npc-add-registered-private.ndjson")};
        std::string raw;
        std::getline(in, raw);
        std::getline(in, raw);
        const auto line = protocol_native::decode_line(raw);
        const auto& status = std::get<protocol_native::Status>(line.payload);
        const auto entry = protocol_native::object_npc_entry(status);
        require(entry && entry->name == "Whispering Skull" && entry->is_private, "registered private object npc failed to decode");
    }

    // Decode listed-private response: first public (false), second private (true).
    {
        std::istringstream in{read("valid/response-npc-add-listed-private.ndjson")};
        std::string raw;
        std::getline(in, raw);
        std::getline(in, raw);
        const auto first = protocol_native::object_npc_entry(std::get<protocol_native::Status>(protocol_native::decode_line(raw).payload));
        std::getline(in, raw);
        const auto second = protocol_native::object_npc_entry(std::get<protocol_native::Status>(protocol_native::decode_line(raw).payload));
        require(first && first->name == "Skully" && !first->is_private, "listed public object npc decoded as private");
        require(second && second->name == "Whispering Skull" && second->is_private, "listed private object npc failed to decode");
    }

    // Non-boolean private in status detail is rejected by object_npc_entry.
    {
        std::istringstream in{read("invalid/response-npc-add-registered-private-nonbool.ndjson")};
        std::string raw;
        std::getline(in, raw);
        std::getline(in, raw);
        const auto& status = std::get<protocol_native::Status>(protocol_native::decode_line(raw).payload);
        require(!protocol_native::object_npc_entry(status).has_value(), "non-boolean private accepted by object_npc_entry");
    }

    // Private object turns omit conversation_id on both input_text and input_audio, and reject rechat_roster.
    protocol_native::EventContext turn_ctx{"session:flat:objectnpc", "req-priv-1", "turn-priv-1", "flat", "0.1.0", "1.11.240", 2,
        {"dialogue.text", "dialogue.turn_ownership", "dialogue.conversation", "dialogue.manual_group.v1", "control.menu"}, 2, 7,
        "3f6c1d52-8a74-4b1e-9c3a-5d2e7f0a9b11"};
    protocol_native::ControlSelection priv_controls{"STANDARD", 1};
    priv_controls.direct = true;
    priv_controls.private_object = true;
    const auto priv_text = protocol_native::encode_input_text(turn_ctx, "Whisper to me.", priv_controls);
    require(priv_text.find("conversation_id") == std::string::npos, "private object input_text leaked conversation_id");
    require(protocol_native::carrier_conversation_id(priv_text).empty(), "private object input_text expected conversation echo");
    const protocol_native::Media wav{"media/0123456789abcdef0123456789abcdef", "audio/wav",
        "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef", 64};
    const auto priv_audio = protocol_native::encode_input_audio(turn_ctx, wav, priv_controls);
    require(priv_audio.find("conversation_id") == std::string::npos, "private object input_audio leaked conversation_id");
    auto bad_roster = priv_controls;
    bad_roster.direct = false;
    bad_roster.rechat_roster.push_back(skull);
    bool refused = false;
    try { (void)protocol_native::encode_input_text(turn_ctx, "Hi", bad_roster); }
    catch (const std::invalid_argument&) { refused = true; }
    require(refused, "private object turn accepted rechat_roster");
}

int main(int argc,char** argv){
 try{
  actor_stats_tests();
  notify_wake_tests();
  actor_condition_tests();
  readable_note_codec_tests();
  enemy_awareness_tests();
  if(argc==2) object_npc_private_voice_codec_tests(argv[1]);
  if(argc==2) native_turn_receipt_tests(argv[1]);
  if(argc==2) talking_object_tests(argv[1]);
  if(argc==2) observed_dialogue_tests(argv[1]);
  if(argc==2) conversation_tests(argv[1]);
  if(argc==2) reading_event_tests(argv[1]);
  if(argc==2) location_catalog_tests(argv[1]);
  if(argc==2) runtime_actor_tests(argv[1]);
  verified_wait_tests();
  if(argc!=2) throw std::runtime_error{"root required"};
  std::ifstream in{std::string{argv[1]}+"/../protocol/v1/fixtures/valid/response.ndjson"};
  std::vector<synth::protocol_native::Line> lines; std::string raw;
  while(std::getline(in,raw)) if(!raw.empty()) lines.push_back(synth::protocol_native::decode_line(raw));
  if(lines.size()!=4 || !std::holds_alternative<synth::protocol_native::Start>(lines[0].payload) || !std::holds_alternative<synth::protocol_native::Dialogue>(lines[1].payload) || !std::holds_alternative<synth::protocol_native::Action>(lines[2].payload) || !std::holds_alternative<synth::protocol_native::End>(lines[3].payload)) throw std::runtime_error{"fixture types"};
  const auto& dialogue=std::get<synth::protocol_native::Dialogue>(lines[1].payload);
  if(!dialogue.speech || dialogue.speech->cache_key!="0123456789abcdef0123456789abcdef" || dialogue.speech->status!="pending") throw std::runtime_error{"speech fixture"};
  {
    std::ifstream source{std::string{argv[1]}+"/../protocol/v1/fixtures/valid/response.ndjson"};
    std::string legacy; std::getline(source,legacy); std::getline(source,legacy);
    legacy.insert(legacy.find("\"speaker\":"),"\"listener\":{\"form_id\":\"0x00000014\",\"origin_plugin\":\"Fallout4.esm\",\"playthrough_id\":\"save-1\"},");
    bool refused=false;
    try { (void)synth::protocol_native::decode_line(legacy); }
    catch(const std::invalid_argument&) { refused=true; }
    if(!refused) throw std::runtime_error{"v1 must reject listener extension"};
  }
  const auto& action=std::get<synth::protocol_native::Action>(lines[2].payload);
  if(action.idempotency_key!="idem-action-1" || lines[2].turn_id!="turn-text-1") throw std::runtime_error{"correlation"};
  std::ifstream sheathe_in{std::string{argv[1]}+"/../protocol/v1/fixtures/valid/response-sheathe.ndjson"};
  std::getline(sheathe_in, raw);
  std::getline(sheathe_in, raw);
  const auto sheathe_line=synth::protocol_native::decode_line(raw);
  const auto& sheathe_action=std::get<synth::protocol_native::Action>(sheathe_line.payload);
  if(sheathe_action.name!="sheathe_weapon" || sheathe_action.capability!="action.sheathe_weapon" ||
     sheathe_action.actor.origin_plugin!="Fallout4.esm") throw std::runtime_error{"sheathe action fixture"};
  std::ifstream end_conversation_in{std::string{argv[1]}+"/../protocol/v1/fixtures/valid/response-end-conversation.ndjson"};
  std::getline(end_conversation_in, raw);
  std::getline(end_conversation_in, raw);
  const auto end_conversation_line=synth::protocol_native::decode_line(raw);
  const auto& end_conversation_action=std::get<synth::protocol_native::Action>(end_conversation_line.payload);
  if(end_conversation_action.name!="end_conversation" ||
     end_conversation_action.capability!="action.end_conversation" ||
     end_conversation_line.runtime_variant!="vr") throw std::runtime_error{"end conversation action fixture"};
  synth::protocol_native::ActionResultEvent event{"session:flat:test","req-action-result-1","turn-text-1","flat","0.1.0","1.10.163",2,{"dialogue.text","action.inspect_actor"},action.action_id,action.idempotency_key,"succeeded","Actor is present in the current snapshot."};
  const auto encoded=synth::protocol_native::encode_action_result(event);
  const auto parsed=synth::json::parse(encoded);
  if(synth::protocol_native::text(parsed,"schema")!="synth.event.v1" || synth::protocol_native::text(synth::protocol_native::required(synth::protocol_native::required(parsed,"payload"),"result"),"idempotency_key")!="idem-action-1") throw std::runtime_error{"result encoding"};
  const synth::protocol_native::EventContext context{"session:flat:test","activate:2:1","turn:2:2","flat","0.1.0","1.11.240",2,{"agents.manage"}};
  const synth::protocol_native::Identity actor{"0x0001A4D7","Fallout4.esm","save:fo4:001","Preston Garvey"};
  {
    auto owner = context;
    owner.protocol_version = 2;
    owner.capabilities = {"context.combat_targets"};
    synth::protocol_native::ActorState state;
    state.actor = actor; state.alive = true; state.in_combat = true;
    state.combat_target = synth::protocol_native::CombatTargetState{"identified",
      synth::protocol_native::Identity{"0xFF000123", "Fallout4.esm", actor.playthrough_id, "Deathclaw"}, "DeathclawRace"};
    const auto player = synth::protocol_native::Identity{"0x00000014", "Fallout4.esm", actor.playthrough_id, "Player"};
    for (const auto* lane : {"flat", "vr"}) {
      owner.runtime_variant = lane;
      const auto encoded = synth::json::parse(synth::protocol_native::encode_context(owner, actor.playthrough_id, 1, player, actor,
        {actor}, {state}));
      const auto& payload = synth::protocol_native::required(encoded, "payload");
      if (synth::protocol_native::required(payload, "audience").as_array().size() != 1)
        throw std::runtime_error{"combat opponent gained audience membership"};
      const auto& observed = synth::protocol_native::required(synth::protocol_native::required(payload, "actor_states").as_array().front(), "combat_target");
      if (synth::protocol_native::text(synth::protocol_native::required(observed, "actor"), "form_id") != "0xFF000123")
        throw std::runtime_error{"exact combat target lost"};
    }
    for (int bad = 0; bad < 11; ++bad) {
      auto event = owner; auto invalid = state;
      if (bad == 0) event.capabilities.clear();
      if (bad == 1) event.protocol_version = 1;
      if (bad == 2) invalid.combat_target->observation = "unavailable";
      if (bad == 3) invalid.combat_target->actor.reset();
      if (bad == 4) invalid.combat_target->actor = actor;
      if (bad == 5) invalid.combat_target->actor->playthrough_id = "foreign:save";
      if (bad == 6) invalid.combat_target->actor->form_id = "0x00000000";
      if (bad == 7) invalid.combat_target->actor->form_id = "0xGG000123";
      if (bad == 8) invalid.combat_target->actor->display_name.clear();
      if (bad == 9) invalid.in_combat = false;
      if (bad == 10) invalid.alive = false;
      bool refused = false;
      try { (void)synth::protocol_native::encode_context(event, actor.playthrough_id, 1, player, actor, {actor}, {invalid}); }
      catch (const std::invalid_argument&) { refused = true; }
      if (!refused) throw std::runtime_error{"invalid combat target encoded: " + std::to_string(bad)};
    }
  }
  {
    auto owner=context;owner.protocol_version=2;
    owner.capabilities={"context.combat_contacts","context.combat_targets","dialogue.turn_ownership"};
    const synth::protocol_native::Identity player{"0x00000014","Fallout4.esm",actor.playthrough_id,"Player"};
    synth::protocol_native::ActorState state;state.actor=actor;state.alive=true;
    state.combat_contacts=std::vector<synth::protocol_native::CombatContactState>{{
      {"0x002377B6","Fallout4.esm",actor.playthrough_id,"Mole Rat"},player,"MoleratRace",350,true,true,"visible"}};
    const auto encode=[&](const auto& envelope,const auto& observed) {
      return synth::json::parse(synth::protocol_native::encode_context(envelope,actor.playthrough_id,1,player,actor,{actor},{observed}));
    };
    const auto wire=encode(owner,state);
    const auto& payload=synth::protocol_native::required(wire,"payload");
    if (synth::protocol_native::required(payload,"audience").as_array().size()!=1)
      throw std::runtime_error{"visual contact became a witness"};
    const auto& contacts=synth::protocol_native::required(synth::protocol_native::required(payload,"actor_states").as_array()[0],"combat_contacts").as_array();
    if (contacts.size()!=1 || synth::protocol_native::text(synth::protocol_native::required(contacts[0],"actor"),"display_name")!="Mole Rat")
      throw std::runtime_error{"visual contact identity lost"};
    for (int bad=0;bad<20;++bad) {
      auto envelope=owner;auto observed=state;auto& contact=observed.combat_contacts->front();
      if(bad==0) envelope.capabilities.clear();
      if(bad==1) envelope.runtime_variant="vr";
      if(bad==2) envelope.protocol_version=1;
      if(bad==3) observed.alive=false;
      if(bad==4) observed.disabled=true;
      if(bad==5) contact.actor=actor;
      if(bad==6) contact.actor=player;
      if(bad==7) contact.actor.playthrough_id="foreign";
      if(bad==8) contact.target.playthrough_id="foreign";
      if(bad==9) contact.target.form_id="0x00000015";
      if(bad==10) contact.actor.display_name.clear();
      if(bad==11) contact.distance=2001;
      if(bad==12) contact.hostile=false;
      if(bad==13) contact.in_combat=false;
      if(bad==14) contact.line_of_sight="unknown";
      if(bad==15) observed.combat_contacts->push_back(contact);
      if(bad==16) observed.combat_contacts->assign(9,synth::protocol_native::CombatContactState{contact});
      if(bad==17) contact.actor.form_id="0x00000000";
      if(bad==18) { observed.combat_contacts->clear();observed.alive=false; }
      if(bad==19) { observed.combat_contacts->clear();observed.actor=player; }
      bool refused=false;try{(void)encode(envelope,observed);}catch(const std::invalid_argument&){refused=true;}
      if(!refused) throw std::runtime_error{"invalid visual contact accepted: "+std::to_string(bad)};
    }
    // Core enrichment copies only the same actor's valid observation; unrelated actors cannot inherit it.
    synth::core::ActorSnapshot npc{0x1A4D7,"Preston",{},"Fallout4.esm",actor.playthrough_id};
    synth::core::CombatContactSnapshot contact{{0x2377B6,"Fallout4.esm",actor.playthrough_id,"Mole Rat","MoleratRace"},
      {0x14,"Fallout4.esm",actor.playthrough_id,"Player",{}},350,true,true,true};
    const auto enriched=npc.with_combat_contacts({contact});
    if(npc.with_details_from(enriched).combat_contacts().size()!=1 || !npc.combat_contacts().empty())
      throw std::runtime_error{"contact enrichment ownership failed"};
  }
  {
    auto observed=event; observed.protocol_version=2; observed.context_sequence=7;
    observed.capabilities={"dialogue.turn_ownership","action.inventory_observation","context.inventory_512"};
    const synth::protocol_native::InventoryItem rifle{"0x00000001","Fallout4.esm","Rifle",1,43,100,8,true};
    observed.inventory=synth::protocol_native::ActionInventoryObservation{actor,{rifle},"complete"};
    for (const std::string quality:{"complete","partial","unavailable"}) {
      auto value=observed; value.inventory->observation=quality;
      if (quality=="unavailable") value.inventory->items.clear();
      const auto wire=synth::json::parse(synth::protocol_native::encode_action_result(value));
      const auto& result=synth::protocol_native::required(synth::protocol_native::required(wire,"payload"),"result");
      if (synth::protocol_native::text(result,"schema")!="synth.action.result.v2" ||
          synth::protocol_native::text(synth::protocol_native::required(result,"inventory"),"observation")!=quality)
        throw std::runtime_error{"post-action observation lost"};
    }
    auto extended=observed; extended.inventory->items.assign(512,rifle);
    (void)synth::protocol_native::encode_action_result(extended);
    for (int bad=0;bad<16;++bad) {
      auto value=observed;
      if(bad==0) value.capabilities.clear();
      if(bad==1) value.protocol_version=1;
      if(bad==2) value.context_sequence=0;
      if(bad==3) value.inventory->items.assign(513,rifle);
      if(bad==4) { value.inventory->items.assign(33,rifle); value.runtime_variant="vr"; }
      if(bad==5) { value.inventory->items.assign(33,rifle); value.capabilities.pop_back(); }
      if(bad==6) value.inventory->observation="unknown";
      if(bad==7) value.inventory->observation="unavailable";
      if(bad==8) value.inventory->actor.form_id="0xGG000001";
      if(bad==9) value.inventory->actor.playthrough_id="bad/save";
      if(bad==10) value.inventory->items[0].origin_plugin="bad.dll";
      if(bad==11) value.inventory->items[0].count=0;
      if(bad==12) value.inventory->items[0].weight=100001;
      if(bad==13) value.inventory->items[0].form_type=65536;
      if(bad==14) value.inventory->items[0].display_name="   ";
      if(bad==15) value.inventory->items[0].value=-1;
      bool refused=false;
      try { (void)synth::protocol_native::encode_action_result(value); }
      catch(const std::invalid_argument&) { refused=true; }
      if(!refused) throw std::runtime_error{"invalid inventory receipt encoded: "+std::to_string(bad)};
    }
  }
  {
    auto paired=event; paired.protocol_version=2; paired.context_sequence=7;
    paired.capabilities={"dialogue.turn_ownership","action.inventory_observation","action.give_item_to","action.transfer_inventory","context.inventory_512"};
    const synth::protocol_native::InventoryItem item{"0x00000001","Fallout4.esm","Rifle",1,43,100,8,false};
    paired.transfer=synth::protocol_native::ActionTransferObservation{{actor,{},"complete"},
      {{"0x00000014","Fallout4.esm",actor.playthrough_id,"Sole Survivor"},{item},"complete"}};
    for (const std::string quality:{"complete","partial","unavailable"}) {
      auto value=paired;value.transfer->recipient.observation=quality;
      if(quality=="unavailable") value.transfer->recipient.items.clear();
      const auto wire=synth::json::parse(synth::protocol_native::encode_action_result(value));
      const auto& result=synth::protocol_native::required(synth::protocol_native::required(wire,"payload"),"result");
      if(synth::protocol_native::text(result,"schema")!="synth.action.transfer-result.v2" ||
         synth::protocol_native::text(synth::protocol_native::required(result,"recipient_inventory"),"observation")!=quality ||
         synth::protocol_native::text(synth::protocol_native::required(result,"inventory"),"observation")!="complete")
        throw std::runtime_error{"paired observation qualities conflated"};
    }
    auto extended=paired;extended.transfer->donor.items.assign(512,item);extended.transfer->recipient.items.assign(512,item);
    (void)synth::protocol_native::encode_action_result(extended);
    for(int bad=0;bad<20;++bad) {
      auto value=paired;
      if(bad<4) value.capabilities.erase(value.capabilities.begin()+bad);
      if(bad==4) value.runtime_variant="vr";
      if(bad==5) value.protocol_version=1;
      if(bad==6) value.context_sequence=0;
      if(bad==7) value.inventory=value.transfer->donor;
      if(bad==8) value.transfer->recipient.actor=value.transfer->donor.actor;
      if(bad==9) {value.transfer->recipient.actor.form_id="0x0001a4d7";value.transfer->recipient.actor.origin_plugin="Other.esp";}
      if(bad==10) value.transfer->recipient.actor.playthrough_id="other:save";
      if(bad==11) value.transfer->recipient.items.assign(513,item);
      if(bad==12) {value.transfer->recipient.items.assign(33,item);value.capabilities.pop_back();}
      if(bad==13) {value.transfer->donor.items.assign(33,item);value.capabilities.pop_back();}
      if(bad==14) value.transfer->recipient.observation="unavailable";
      if(bad==15) value.transfer->recipient.actor.form_id="0xGG000014";
      if(bad==16) value.transfer->recipient.items[0].count=0;
      if(bad==17) value.transfer->recipient.items[0].origin_plugin="../Other.esp";
      if(bad==18) value.transfer->donor.observation="unknown";
      if(bad==19) {
        auto large=item;large.display_name=std::string(255,'\x01');large.origin_plugin=std::string(251,'\x01')+".esm";
        value.transfer->donor.items.assign(512,large);value.transfer->recipient.items.assign(512,large);
      }
      bool refused=false;
      try{(void)synth::protocol_native::encode_action_result(value);}
      catch(const std::invalid_argument&){refused=bad!=19;}
      catch(const synth::json::ByteLimitError&){refused=bad==19;}
      if(!refused) throw std::runtime_error{"invalid paired receipt encoded: "+std::to_string(bad)};
    }
  }
  const synth::protocol_native::LoadedPlugin plugin{"Fallout4.esm","00",false,0,0,0};
  const auto initialized=synth::json::parse(synth::protocol_native::encode_init(context,"en-US",false,{plugin}));
  if(!synth::protocol_native::required(synth::protocol_native::required(initialized,"payload"),"plugins").is_array()) throw std::runtime_error{"loaded plugin encoding"};
  const auto activation=synth::json::parse(synth::protocol_native::encode_activate(context,actor,"manual"));
  if(synth::protocol_native::text(activation,"type")!="activate" || synth::protocol_native::text(synth::protocol_native::required(activation,"payload"),"source")!="manual") throw std::runtime_error{"activation encoding"};
  const auto trigger=synth::json::parse(synth::protocol_native::encode_trigger(context,"rechat",actor));
  if(synth::protocol_native::text(trigger,"type")!="trigger" || synth::protocol_native::text(synth::protocol_native::required(trigger,"payload"),"kind")!="rechat") throw std::runtime_error{"trigger encoding"};
  auto owned_context=context; owned_context.protocol_version=2; owned_context.context_sequence=7;
  owned_context.capabilities={"dialogue.turn_ownership","dialogue.rechat.ownership"};
  const synth::protocol_native::RechatParent parent{"parent:request","parent:line"};
  const auto encode_rechat=[&](const auto& owner, std::string kind, std::optional<synth::protocol_native::RechatParent> origin) {
    return synth::protocol_native::encode_trigger(owner,std::move(kind),actor,std::nullopt,std::nullopt,std::nullopt,
      std::nullopt,std::nullopt,std::nullopt,std::move(origin));
  };
  for(const std::string lane:{"flat","vr"}) {
    owned_context.runtime_variant=lane;
    const auto wire=synth::json::parse(encode_rechat(owned_context,"rechat",parent));
    const auto& payload=synth::protocol_native::required(wire,"payload");
    if(synth::protocol_native::text(payload,"reply_to_request_id")!=parent.request_id ||
       synth::protocol_native::text(payload,"reply_to_line_id")!=parent.line_id)
      throw std::runtime_error{"exact rechat parent lost"};
  }
  for(int bad=0;bad<8;++bad) {
    auto owner=owned_context; auto origin=std::optional{parent}; std::string kind="rechat";
    if(bad==0) origin.reset();
    if(bad==1) origin->line_id="";
    if(bad==2) origin->request_id=std::string(129,'a');
    if(bad==3) origin->line_id="bad/line";
    if(bad==4) owner.capabilities.clear();
    if(bad==5) owner.protocol_version=1;
    if(bad==6) owner.context_sequence=0;
    if(bad==7) kind="bored";
    bool rejected=false;
    try { (void)encode_rechat(owner,kind,origin); } catch(const std::invalid_argument&) { rejected=true; }
    if(!rejected) throw std::runtime_error{"invalid rechat parent accepted"};
  }
    {
      synth::core::SceneIdentity physical{0x18AA2, 0x3C, "Fallout4.esm", "Fallout4.esm"};
      synth::protocol_native::WorldState world{"Place", "Duplicate Cell Name", "Commonwealth", "", false, 42, physical};
      const auto legacy=synth::json::write(synth::protocol_native::world_state_value(world));
      if(legacy.find("\"scene\"")!=std::string::npos) throw std::runtime_error{"scene leaked to unnegotiated peer"};
      const auto value=synth::protocol_native::world_state_value(world,true);
      const auto& scene=synth::protocol_native::required(value,"scene");
      if(synth::protocol_native::text(synth::protocol_native::required(scene,"cell"),"form_id")!="0x00018AA2")
        throw std::runtime_error{"physical cell identity lost"};
      auto replacement=physical; replacement.cell_form_id++;
      if(replacement==physical) throw std::runtime_error{"distinct cells collapsed"};
      replacement=physical; replacement.worldspace_origin_plugin="Other.esp";
      if(replacement==physical) throw std::runtime_error{"distinct worlds collapsed"};
      world.interior=true;
      bool rejected=false;
      try { (void)synth::protocol_native::world_state_value(world,true); } catch(const std::invalid_argument&) { rejected=true; }
      if(!rejected) throw std::runtime_error{"interior retained an exterior worldspace"};
      world.scene=synth::core::SceneIdentity{0x18AA2,0,"Fallout4.esm",""};
      (void)synth::protocol_native::world_state_value(world,true);
    }
    {
      using synth::core::LocationAncestryEnd;
      const std::vector<synth::core::LoadedPlugin> plugins{{"Fallout4.esm",false,0,0,0,"00"},
          {"Interiors.esp",false,0x21,0,0x21,"21"},{"Tiny.esl",true,0xFE,2,2,"FE002"}};
      if(synth::core::plugin_local_form_id(0x2101F2A3,"Interiors.esp",plugins)!=0x01F2A3U ||
         synth::core::plugin_local_form_id(0xFE002801,"Tiny.esl",plugins)!=0x801U ||
         synth::core::plugin_local_form_id(0x2201F2A3,"Interiors.esp",plugins) ||
         synth::core::plugin_local_form_id(0xFE003801,"Tiny.esl",plugins) ||
         synth::core::plugin_local_form_id(0xFF000801,"Tiny.esl",plugins) ||
         synth::core::plugin_local_form_id(0x0001F2A3,"Missing.esp",plugins))
        throw std::runtime_error{"location FormID decoded outside its loaded plugin slot"};
      const synth::core::LocalLocationIdentity basement{"Interiors.esp",0x000801,"Basement"};
      if(basement.same_form({"Tiny.esl",0x000801,"Basement"}) || !basement.same_form({"interiors.ESP",0x000801,"Other"}))
        throw std::runtime_error{"same display name collapsed distinct plugin-local locations"};
      synth::protocol_native::WorldState world{"Basement","BasementCell","","",true,42,std::nullopt,
          synth::core::LocationIdentity{0x21000801,"Interiors.esp"},
          synth::core::LocationAncestry{{basement,{"Fallout4.esm",0x0001F2A3,"Diamond City"},{"Fallout4.esm",0x00000020,"Commonwealth"}},
              LocationAncestryEnd::root}};
      if(synth::json::write(synth::protocol_native::world_state_value(world,false,true)).find("location_ancestry")!=std::string::npos ||
         synth::json::write(synth::protocol_native::world_state_value(world,false,false,true)).find("location_ancestry")!=std::string::npos)
        throw std::runtime_error{"location ancestry leaked to an unnegotiated peer"};
      const auto value=synth::protocol_native::world_state_value(world,false,true,true);
      const auto& ancestry=synth::protocol_native::required(value,"location_ancestry");
      const auto& chain=synth::protocol_native::required(ancestry,"chain").as_array();
      if(synth::protocol_native::text(ancestry,"end")!="root" || chain.size()!=3 ||
         synth::protocol_native::text(chain[0],"local_form_id")!="0x000801" ||
         synth::protocol_native::text(chain[1],"local_form_id")!="0x01F2A3")
        throw std::runtime_error{"plugin-local location ancestry lost"};
      for(int bad=0;bad<5;++bad) {
        auto invalid=world;auto& broken=*invalid.location_ancestry;
        if(bad==0) broken.chain.push_back(broken.chain[1]);                     // repeated location is a cycle, never a parent
        if(bad==1) invalid.location_ref->form_id=0x21000802;                    // first entry is another form
        if(bad==2) broken.end=LocationAncestryEnd::depth_limit;                 // truncation claimed below the bound
        if(bad==3) broken.chain.clear();
        if(bad==4) for(std::uint32_t extra=1;broken.chain.size()<=synth::core::maximum_location_ancestry;++extra)
            broken.chain.push_back({"Extra.esp",extra,""});
        bool rejected=false;
        try { (void)synth::protocol_native::world_state_value(invalid,false,true,true); } catch(const std::invalid_argument&) { rejected=true; }
        if(!rejected) throw std::runtime_error{"invalid location ancestry accepted"};
      }
      world.location_ancestry->chain.pop_back();world.location_ancestry->end=LocationAncestryEnd::unresolved;
      if(synth::protocol_native::text(synth::protocol_native::required(synth::protocol_native::world_state_value(world,false,true,true),
          "location_ancestry"),"end")!="unresolved") throw std::runtime_error{"unresolved parent was presented as a root"};
      for(std::uint32_t extra=1;world.location_ancestry->chain.size()<synth::core::maximum_location_ancestry;++extra)
          world.location_ancestry->chain.push_back({"Extra.esp",extra,""});
      for(const auto end:{LocationAncestryEnd::root,LocationAncestryEnd::unresolved,LocationAncestryEnd::cycle,LocationAncestryEnd::depth_limit}) {
          world.location_ancestry->end=end;
          if(!world.location_ancestry->valid()) throw std::runtime_error{"valid ancestry end at depth bound was dropped"};
      }
    }
    {
      auto owner=owned_context; owner.capabilities.push_back("dialogue.rechat.scene");
      auto fresh=parent; fresh.scene_context_sequence=8;
      const auto wire=synth::json::parse(encode_rechat(owner,"rechat",fresh));
      if(synth::protocol_native::integer(wire,"context_sequence")!=7 ||
         synth::protocol_native::integer(synth::protocol_native::required(wire,"payload"),"scene_context_sequence")!=8)
        throw std::runtime_error{"fresh scene replaced immutable chain ownership"};
      for(int bad=0;bad<6;++bad) {
        auto invalid=owner; auto scene=fresh;
        if(bad==0) scene.scene_context_sequence.reset();
        if(bad==1) invalid.capabilities.pop_back();
        if(bad==2) scene.scene_context_sequence=0;
        if(bad==3) scene.scene_context_sequence=7;
        if(bad==4) scene.scene_context_sequence=9007199254740992ULL;
        if(bad==5) invalid.protocol_version=1;
        bool rejected=false;
        try { (void)encode_rechat(invalid,"rechat",scene); } catch(const std::invalid_argument&) { rejected=true; }
        if(!rejected) throw std::runtime_error{"invalid fresh scene reference accepted"};
      }
    }
    const auto combat=synth::json::parse(synth::protocol_native::encode_trigger(context,"combat_bark",actor));
  if(synth::protocol_native::text(synth::protocol_native::required(combat,"payload"),"kind")!="combat_bark") throw std::runtime_error{"combat trigger encoding"};
  const auto greeting=synth::json::parse(synth::protocol_native::encode_trigger(context,"auto_greeting",actor,834000000000ULL));
  if(synth::protocol_native::integer(synth::protocol_native::required(greeting,"payload"),"game_time_ticks")!=834000000000ULL) throw std::runtime_error{"greeting time encoding"};
  const auto reaction=synth::json::parse(synth::protocol_native::encode_trigger(context,"external_reaction",actor,std::nullopt,std::string{"React to the explosion."}));
  if(synth::protocol_native::text(synth::protocol_native::required(reaction,"payload"),"instruction")!="React to the explosion.") throw std::runtime_error{"external reaction encoding"};
  const auto exact_tts=synth::json::parse(synth::protocol_native::encode_trigger(context,"external_tts",actor,std::nullopt,std::nullopt,std::string{"Keep this spacing."}));
  if(synth::protocol_native::text(synth::protocol_native::required(exact_tts,"payload"),"text")!="Keep this spacing.") throw std::runtime_error{"external TTS encoding"};
  const auto profile_refresh=synth::json::parse(synth::protocol_native::encode_profile_refresh(context,{actor},true));
  if(synth::protocol_native::text(profile_refresh,"type")!="profile_refresh" ||
     synth::protocol_native::required(synth::protocol_native::required(profile_refresh,"payload"),"actors").as_array().size()!=1 ||
     !synth::protocol_native::required(synth::protocol_native::required(profile_refresh,"payload"),"include_narrator").as_bool()) throw std::runtime_error{"profile refresh encoding"};
  const auto visual=synth::protocol_native::decode_visual_response("{\"schema\":\"synth.visual_context.response.v1\",\"request_id\":\"visual:2:1\",\"turn_id\":\"turn:2:2\",\"generation\":2,\"capture_id\":\"capture:2:3\",\"ok\":true,\"status\":\"success\",\"description\":\"A settlement.\"}");
  if(!visual.ok || visual.generation!=2 || visual.detail!="A settlement.") throw std::runtime_error{"visual response decoding"};
  const auto replayed_visual=synth::protocol_native::decode_visual_response("{\"schema\":\"synth.visual_context.response.v1\",\"request_id\":\"visual:2:1\",\"turn_id\":\"turn:2:2\",\"generation\":2,\"capture_id\":\"capture:2:3\",\"ok\":true,\"status\":\"success\",\"record_id\":1,\"replayed\":true}");
  if(!replayed_visual.ok) throw std::runtime_error{"visual replay decoding"};
  const std::string psha(64,'b');
  const auto portrait_kept_visual=synth::protocol_native::decode_visual_response("{\"schema\":\"synth.visual_context.response.v1\",\"request_id\":\"visual:2:1\",\"turn_id\":\"turn:2:2\",\"generation\":2,\"capture_id\":\"capture:2:3\",\"ok\":true,\"status\":\"success\",\"code\":\"portrait_kept\",\"portrait_media\":{\"schema\":\"synth.media.v1\",\"media_id\":\"media/"+psha+"\",\"content_type\":\"image/jpeg\",\"sha256\":\""+psha+"\",\"size\":2048}}");
  if(!portrait_kept_visual.ok || portrait_kept_visual.code!="portrait_kept" || !portrait_kept_visual.portrait_media || portrait_kept_visual.portrait_media->media_id!="media/"+psha) throw std::runtime_error{"visual portrait_kept decoding"};
  const auto portrait_kept_nomedia=synth::protocol_native::decode_visual_response("{\"schema\":\"synth.visual_context.response.v1\",\"request_id\":\"visual:2:1\",\"turn_id\":\"turn:2:2\",\"generation\":2,\"capture_id\":\"capture:2:3\",\"ok\":true,\"status\":\"success\",\"code\":\"portrait_kept\"}");
  if(!portrait_kept_nomedia.ok || portrait_kept_nomedia.code!="portrait_kept" || portrait_kept_nomedia.portrait_media.has_value()) throw std::runtime_error{"visual portrait_kept no-media decoding"};
  const synth::protocol_native::ActorState state{actor,"0x0001A4D7","Fallout4.esm",10.0,20.0,30.0,125.0,true,false,false,false,false,10,
                                                  "HumanRace","male","MaleBoston",true,82.5,65.0,
                                                  {{"0x0001F66A","Fallout4.esm","Laser Musket",1,41,57,8.0,true}},
                                                  "visible",
                                                  {{"0x0005DE41","Fallout4.esm","MinutemenFaction","MinutemenFaction",0}},
                                                  "effective","alive","normal",false,12.5,false,true,false,
                                                  {true,"0x000A2420","Fallout4.esm","SandboxPackage","SandboxPackage"},"complete"};
  const synth::protocol_native::WorldState world{"Sanctuary Hills","SanctuaryExt","Commonwealth","CommonwealthClear",false,834000000000ULL};
  const synth::protocol_native::QuestState quest{"0x000229E5","Fallout4.esm","When Freedom Calls","Min00",45,1,{"Join Preston Garvey in Sanctuary"}};
  const synth::protocol_native::NearbyItemState nearby_item{"0xFF001234","0x00004822","0x00018AA2",std::nullopt,"Fallout4.esm","Fallout4.esm","10mm Pistol",12,22,30,14.14,4.2,1,43,50,false,true,false};
  const synth::protocol_native::PointOfInterestState poi{"0x0001A6D8","0x0001A6D7","0x00018AA2",std::string{"Fallout4.esm"},"Fallout4.esm","Fallout4.esm","Sanctuary workshop door","door",40,20,30,40,false,false};
  const auto context_event=synth::json::parse(synth::protocol_native::encode_context(context,"save:fo4:001",12,actor,actor,{actor},{state},world,{quest},{nearby_item},{poi},std::nullopt,"complete","partial","cached","partial"));
  const auto& environment_payload=synth::protocol_native::required(context_event,"payload");
  if(synth::protocol_native::text(environment_payload,"audience_observation")!="partial") throw std::runtime_error{"audience quality encoding"};
  for(const auto quality : {"invented","cached","unavailable"}) {
    bool rejected=false;
    try { (void)synth::protocol_native::encode_context(context,"save:fo4:001",12,actor,actor,{actor},{},{},{},{},{},{},{},{},{},quality); }
    catch(const std::invalid_argument&) {rejected=true;}
    if(!rejected) throw std::runtime_error{"invalid audience quality accepted"};
  }
  if(synth::protocol_native::text(environment_payload,"nearby_items_observation")!="partial" || synth::protocol_native::text(environment_payload,"points_of_interest_observation")!="cached") throw std::runtime_error{"environment quality encoding"};
  for (const auto quality : {"complete","partial","cached","unavailable"}) {
      if(synth::protocol_native::retained_collection_observation(quality,0,0)!=quality ||
         synth::protocol_native::retained_collection_observation(quality,2,1)!=(std::string_view{quality}=="complete"?"partial":quality)) throw std::runtime_error{"environment cap quality"};
  }
  if(synth::protocol_native::text(synth::protocol_native::required(context_event,"payload"),"active_quests_observation")!="complete") throw std::runtime_error{"quest collection quality encoding"};
  if(!synth::protocol_native::required(synth::protocol_native::required(context_event,"payload"),"actor_states").is_array()) throw std::runtime_error{"actor state encoding"};
  const auto& encoded_state = synth::protocol_native::required(synth::protocol_native::required(context_event,"payload"),"actor_states").as_array().front();
  if(synth::protocol_native::required(encoded_state,"base_form_id").as_string() != "0x0001A4D7" ||
     synth::protocol_native::required(encoded_state,"base_origin_plugin").as_string() != "Fallout4.esm" ||
     synth::protocol_native::required(encoded_state,"voice_type").as_string() != "MaleBoston" ||
     !synth::protocol_native::required(encoded_state,"teammate").as_bool()) throw std::runtime_error{"actor semantics encoding"};
  if(synth::protocol_native::required(encoded_state,"inventory").as_array().size()!=1) throw std::runtime_error{"inventory encoding"};
  if(synth::protocol_native::text(encoded_state,"inventory_observation")!="complete") throw std::runtime_error{"inventory completeness encoding"};
  for (int mode=0;mode<5;++mode) {
      auto owner=context;owner.protocol_version=mode==0?1:2;owner.runtime_variant=mode==2?"vr":"flat";
      if(mode!=1) owner.capabilities.push_back("context.inventory_512");
      auto inventory_state=state;inventory_state.inventory.assign(mode==4?513:512,state.inventory.front());
      bool rejected=false;
      try { (void)synth::protocol_native::encode_context(owner,"save:fo4:001",12,actor,actor,{actor},{inventory_state}); }
      catch(const std::invalid_argument&) {rejected=true;}
      if(rejected!=(mode!=3)) throw std::runtime_error{"extended inventory codec capability boundary"};
  }
  for (const bool health_available : {false,true}) {
      for (const bool ap_available : {false,true}) {
          auto measured=state;measured.health_percent_available=health_available;measured.action_points_percent_available=ap_available;
          measured.health_percent=0;
          const auto encoded_values=synth::protocol_native::actor_state_value(measured);
          if(synth::protocol_native::required(encoded_values,"health_percent_available").as_bool()!=health_available ||
             synth::protocol_native::required(encoded_values,"action_points_percent_available").as_bool()!=ap_available ||
             synth::protocol_native::required(encoded_values,"health_percent").as_double()!=0) throw std::runtime_error{"actor value availability encoding"};
      }
  }
  for (const auto observation : {"complete", "partial", "unavailable", "invalid"}) {
      const auto result = synth::protocol_native::inventory_action_result(actor, {}, observation);
      const bool available = std::string_view{observation} == "complete" || std::string_view{observation} == "partial";
      if (result.first != (available ? "succeeded" : "unavailable")) throw std::runtime_error{"inventory availability action"};
      if (available) {
          const auto inventory_detail = synth::json::parse(result.second);
          if (synth::protocol_native::text(inventory_detail,"inventory_observation") != observation ||
              synth::protocol_native::required(inventory_detail,"truncated").as_bool() != (std::string_view{observation} == "partial")) throw std::runtime_error{"empty inventory quality"};
      }
  }
  const auto large_item = synth::json::Value{synth::protocol_native::object({{"display_name", std::string(2000,'x')}})};
  const auto capped_inventory = synth::protocol_native::inventory_action_result(actor, {large_item}, "complete");
  const auto capped_detail = synth::json::parse(capped_inventory.second);
  if (capped_inventory.second.size()>1024 || capped_inventory.first!="succeeded" ||
      !synth::protocol_native::required(capped_detail,"items").as_array().empty() ||
      synth::protocol_native::text(capped_detail,"inventory_observation")!="partial" ||
      !synth::protocol_native::required(capped_detail,"truncated").as_bool()) throw std::runtime_error{"inventory byte limit loses truncation"};
  if(synth::protocol_native::required(encoded_state,"factions").as_array().size()!=1 ||
     synth::protocol_native::text(encoded_state,"faction_observation")!="effective" ||
     synth::protocol_native::text(encoded_state,"faction_completeness")!="partial") throw std::runtime_error{"faction encoding"};
  for (const auto quality : {"complete","partial","unavailable"}) {
      auto explicit_state=state;
      explicit_state.faction_completeness=quality;
      if (std::string_view{quality}=="unavailable") {explicit_state.faction_observation="unavailable";explicit_state.factions.clear();}
      const auto encoded_factions=synth::protocol_native::actor_state_value(explicit_state);
      if(synth::protocol_native::text(encoded_factions,"faction_completeness")!=quality) throw std::runtime_error{"explicit faction completeness encoding"};
  }
  if(synth::protocol_native::text(encoded_state,"life_state")!="alive" ||
     !synth::protocol_native::required(encoded_state,"talking_to_player").as_bool() ||
     synth::protocol_native::text(synth::protocol_native::required(encoded_state,"current_package"),"editor_id")!="SandboxPackage") throw std::runtime_error{"activity encoding"};
  if(synth::protocol_native::text(synth::protocol_native::required(synth::protocol_native::required(context_event,"payload"),"world"),"location")!="Sanctuary Hills") throw std::runtime_error{"world state encoding"};
  if(synth::protocol_native::text(synth::protocol_native::required(synth::protocol_native::required(context_event,"payload"),"active_quests").as_array().front(),"display_name")!="When Freedom Calls") throw std::runtime_error{"quest state encoding"};
  if(synth::protocol_native::required(synth::protocol_native::required(synth::protocol_native::required(context_event,"payload"),"active_quests").as_array().front(),"objectives").as_array().size()!=1) throw std::runtime_error{"quest objectives encoding"};
  for (const auto quality : {"complete","partial","unavailable","cached"}) {
      const auto result=synth::protocol_native::quest_action_result({},quality);
      const bool fresh=std::string_view{quality}=="complete" || std::string_view{quality}=="partial";
      if(result.first!=(fresh?"succeeded":"unavailable")) throw std::runtime_error{"quest freshness action"};
      if(fresh && synth::protocol_native::text(synth::json::parse(result.second),"active_quests_observation")!=quality) throw std::runtime_error{"quest empty quality"};
  }
  const auto capped_quests=synth::protocol_native::quest_action_result({large_item},"complete");
  synth::protocol_native::QuestState tracked_quest{"0x000229E5","Fallout4.esm","Quest","QuestEditor",45,1,{"Find settler"},"complete"};
  if(synth::protocol_native::quest_state_value(tracked_quest,true).find("tracked")) throw std::runtime_error{"unobserved tracking encoded"};
  for (const auto tracked : {false,true}) {
      tracked_quest.tracked=tracked;
      if(synth::protocol_native::quest_state_value(tracked_quest).find("tracked")) throw std::runtime_error{"v1 quest tracking leaked"};
      if(synth::protocol_native::required(synth::protocol_native::quest_state_value(tracked_quest,true),"tracked").as_bool()!=tracked)
          throw std::runtime_error{"tracking boolean lost"};
  }
  if(capped_quests.second.size()>1024 || synth::protocol_native::text(synth::json::parse(capped_quests.second),"active_quests_observation")!="partial") throw std::runtime_error{"quest byte limit quality"};
  if(synth::protocol_native::text(synth::protocol_native::required(synth::protocol_native::required(context_event,"payload"),"nearby_items").as_array().front(),"display_name")!="10mm Pistol") throw std::runtime_error{"nearby item encoding"};
  if(synth::protocol_native::text(synth::protocol_native::required(synth::protocol_native::required(context_event,"payload"),"points_of_interest").as_array().front(),"kind")!="door") throw std::runtime_error{"point of interest encoding"};
  bool rejected=false; try{ (void)synth::protocol_native::decode_line("{\"schema\":\"synth.response.line.v1\"}"); }catch(...){rejected=true;} if(!rejected) throw std::runtime_error{"invalid accepted"};
  rejected=false; try{ (void)synth::protocol_native::decode_line("{\"schema\":\"synth.response.line.v1\",\"protocol_version\":1,\"type\":\"response_end\",\"line_id\":\"line:1\",\"request_id\":\"req:1\",\"turn_id\":\"turn:1\",\"generation\":1,\"game\":\"fo4\",\"runtime_variant\":\"flat\",\"payload\":{\"status\":\"complete\"},\"unexpected\":true}"); }catch(...){rejected=true;} if(!rejected) throw std::runtime_error{"unknown response field accepted"};
  const auto ready=synth::protocol_native::decode_tts_status("{\"schema\":\"synth.tts_status.v1\",\"cache_key\":\"0123456789abcdef0123456789abcdef\",\"status\":\"ready\",\"media\":{\"schema\":\"synth.media.v1\",\"media_id\":\"media/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\",\"content_type\":\"audio/wav\",\"sha256\":\"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\",\"size\":44}}");
  if(!ready.media || ready.status!="ready") throw std::runtime_error{"ready TTS status"};
  {
    // Queued speech: the id rides on the speech block; the result comes back once from /api/v1/messages/<id>.
    using namespace synth::protocol_native;
    const std::string speech_base="{\"schema\":\"synth.speech.v1\",\"utterance_id\":\"u:1\",\"cache_key\":\"0123456789abcdef0123456789abcdef\",\"status\":\"pending\",\"deadline_ms\":30000";
    if(speech(synth::json::parse(speech_base+"}")).message_id!=0) throw std::runtime_error{"speech without a message id"};
    if(speech(synth::json::parse(speech_base+",\"message_id\":42}")).message_id!=42) throw std::runtime_error{"speech message id"};
    for(const char* bad:{",\"message_id\":0}",",\"message_id\":\"42\"}",",\"message_id\":-1}",",\"message_id\":9007199254740992}"}) {
      bool refused=false; try{ (void)speech(synth::json::parse(speech_base+bad)); }catch(...){refused=true;}
      if(!refused) throw std::runtime_error{"bad speech message id accepted"};
    }
    const std::string media_json="{\"schema\":\"synth.media.v1\",\"media_id\":\"media/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\",\"content_type\":\"audio/wav\",\"sha256\":\"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\",\"size\":44}";
    const std::string ready_payload="{\"schema\":\"synth.tts_status.v1\",\"cache_key\":\"0123456789abcdef0123456789abcdef\",\"status\":\"ready\",\"media\":"+media_json+"}";
    const std::string owner="\"message_id\":42,\"message_type\":\"speech\",\"session_id\":\"session-1\",\"request_id\":\"req-1\",\"generation\":3,\"status\":\"delivered\",\"completed_at\":\"2026-11-20T10:00:01Z\",\"delivered_at\":\"2026-11-20T10:00:02Z\"";
    const auto delivered=decode_message_result("{\"schema\":\"synth.message.v1\","+owner+",\"payload\":"+ready_payload+"}");
    if(delivered.message_id!=42 || delivered.session_id!="session-1" || delivered.generation!=3 || !delivered.payload || !delivered.payload->media)
      throw std::runtime_error{"delivered message result"};
    if(judge_queued_speech(delivered,"session-1",3,"0123456789abcdef0123456789abcdef")!=QueuedSpeechVerdict::ready) throw std::runtime_error{"ready queued speech"};
    // Stale: another session, an older generation, or another line's cache key is dropped, never played.
    if(judge_queued_speech(delivered,"session-2",3,"0123456789abcdef0123456789abcdef")!=QueuedSpeechVerdict::stale) throw std::runtime_error{"stale session accepted"};
    if(judge_queued_speech(delivered,"session-1",4,"0123456789abcdef0123456789abcdef")!=QueuedSpeechVerdict::stale) throw std::runtime_error{"stale generation accepted"};
    if(judge_queued_speech(delivered,"session-1",3,"ffffffffffffffffffffffffffffffff")!=QueuedSpeechVerdict::stale) throw std::runtime_error{"other line accepted"};
    const auto failed=decode_message_result("{\"schema\":\"synth.message.v1\","+owner+",\"payload\":{\"schema\":\"synth.tts_status.v1\",\"cache_key\":\"0123456789abcdef0123456789abcdef\",\"status\":\"failed\",\"error_code\":\"synthesis_failed\"}}");
    if(judge_queued_speech(failed,"session-1",3,"0123456789abcdef0123456789abcdef")!=QueuedSpeechVerdict::failed) throw std::runtime_error{"failed queued speech"};
    for(const char* state:{"pending","delivered","cancelled","expired","unknown","unavailable"}) {
      const auto bare=decode_message_result(std::string{"{\"schema\":\"synth.message.v1\",\"message_id\":42,\"status\":\""}+state+"\"}");
      if(bare.status!=state || bare.payload || judge_queued_speech(bare,"session-1",3,"0123456789abcdef0123456789abcdef")!=QueuedSpeechVerdict::stale) throw std::runtime_error{"bare message state"};
    }
    for(const std::string& bad:{std::string{"{\"schema\":\"synth.message.v1\",\"message_id\":42,\"status\":\"delivered\",\"session_id\":\"session-1\"}"},
                                std::string{"{\"schema\":\"synth.message.v1\",\"message_id\":42,\"status\":\"pending\",\"payload\":"}+ready_payload+"}",
                                std::string{"{\"schema\":\"synth.message.v2\",\"message_id\":42,\"status\":\"pending\"}"},
                                std::string{"{\"schema\":\"synth.message.v1\",\"message_id\":0,\"status\":\"pending\"}"},
                                std::string{"{\"schema\":\"synth.message.v1\",\"message_id\":42,\"status\":\"bogus\"}"},
                                std::string{"{\"schema\":\"synth.message.v1\",\"message_id\":42,\"status\":\"pending\",\"text\":\"hi\"}"}}) {
      bool refused=false; try{ (void)decode_message_result(bad); }catch(...){refused=true;}
      if(!refused) throw std::runtime_error{"bad message result accepted"};
    }
  }
  rejected=false; try{ (void)synth::protocol_native::decode_tts_status("{\"schema\":\"synth.tts_status.v1\",\"cache_key\":\"0123456789abcdef0123456789abcdef\",\"status\":\"pending\",\"path\":\"/tmp/voice.wav\"}"); }catch(...){rejected=true;} if(!rejected) throw std::runtime_error{"TTS path leak accepted"};
  rejected=false; try{ (void)synth::protocol_native::decode_visual_response("{\"schema\":\"synth.visual_context.response.v1\",\"request_id\":\"visual:2:1\",\"turn_id\":\"turn:2:2\",\"generation\":2,\"capture_id\":\"capture:2:3\",\"ok\":true,\"status\":\"success\",\"replayed\":\"yes\"}"); }catch(...){rejected=true;} if(!rejected) throw std::runtime_error{"invalid visual replay flag accepted"};
  std::ifstream v2_in{std::string{argv[1]}+"/../protocol/v2/fixtures/valid/response.ndjson"};
  std::size_t v2_lines{};
  while(std::getline(v2_in,raw)) {
   const auto v2_line=synth::protocol_native::decode_line(raw);
   if(v2_line.protocol_version!=2 || v2_line.context_sequence!=7) throw std::runtime_error{"v2 response binding"};
   ++v2_lines;
  }
  if(v2_lines!=4) throw std::runtime_error{"v2 fixture count"};
  auto bound_context=context;
  bound_context.protocol_version=2;
  bound_context.context_sequence=7;
  const auto diary=synth::json::parse(synth::protocol_native::encode_diary_request(bound_context,actor));
  const auto& diary_payload=synth::protocol_native::required(diary,"payload");
  if(synth::protocol_native::text(diary,"type")!="diary_request" || synth::protocol_native::text(diary_payload,"reason")!="manual"
     || synth::protocol_native::required(diary_payload,"include_player").as_bool()
     || synth::protocol_native::required(diary_payload,"include_narrator").as_bool()
     || synth::protocol_native::required(diary_payload,"actors").as_array().size()!=1) throw std::runtime_error{"diary request encoding"};
  const auto v2_input=synth::json::parse(synth::protocol_native::encode_input_text(bound_context,"bound input"));
  const auto narrator_diary=synth::json::parse(synth::protocol_native::encode_diary_request(bound_context,actor,synth::protocol_native::DiaryRole::narrator));
  const auto& narrator_payload=synth::protocol_native::required(narrator_diary,"payload");
  if(!synth::protocol_native::required(narrator_payload,"include_narrator").as_bool()
     || !synth::protocol_native::required(narrator_payload,"actors").as_array().empty()
     || synth::protocol_native::required(narrator_payload,"include_player").as_bool()) throw std::runtime_error{"Narrator diary encoding"};
  if(synth::protocol_native::text(v2_input,"schema")!="synth.event.v2" ||
     synth::protocol_native::integer(v2_input,"context_sequence")!=7) throw std::runtime_error{"v2 input encoding"};
  event.protocol_version=2;
  event.context_sequence=7;
  const auto v2_result=synth::json::parse(synth::protocol_native::encode_action_result(event));
  if(synth::protocol_native::integer(v2_result,"protocol_version")!=2 ||
     synth::protocol_native::integer(v2_result,"context_sequence")!=7) throw std::runtime_error{"v2 result encoding"};
  bound_context.context_sequence=0;
  rejected=false;
  try { (void)synth::protocol_native::encode_input_text(bound_context,"unbound"); }
  catch(const std::invalid_argument&) { rejected=true; }
  if(!rejected) throw std::runtime_error{"v2 unbound input accepted"};
  const synth::core::SavedContext saved{"save:fo4:001", "session:previous", 2, 42};
  bound_context.capabilities.push_back("context.saved_anchor");
  const auto saved_event = synth::json::parse(synth::protocol_native::encode_context(
      bound_context,"save:fo4:001",13,actor,std::nullopt,{}, {},std::nullopt,{}, {}, {}, saved));
  const auto& saved_payload = synth::protocol_native::required(
      synth::protocol_native::required(saved_event,"payload"),"loaded_context");
  if(synth::protocol_native::integer(saved_payload,"context_sequence")!=42 ||
     synth::protocol_native::text(saved_payload,"session_id")!="session:previous")
      throw std::runtime_error{"saved context encoding"};
  for (int invalid = 0; invalid < 3; ++invalid) {
      auto test_context = bound_context;
      auto test_saved = saved;
      if (invalid == 0) test_context.protocol_version = 1;
      if (invalid == 1) test_context.capabilities.clear();
      if (invalid == 2) test_saved.playthrough_id = "other-player";
      rejected = false;
      try { (void)synth::protocol_native::encode_context(test_context,"save:fo4:001",13,actor,
          std::nullopt,{}, {},std::nullopt,{}, {}, {}, test_saved); }
      catch(const std::invalid_argument&) { rejected = true; }
      if(!rejected) throw std::runtime_error{"invalid saved context accepted"};
  }
  auto quest_context=context; quest_context.protocol_version=2; quest_context.capabilities.push_back("context.quest_events");
  const synth::protocol_native::NativeQuestBatch native_batch{"quest:1",{
      {{synth::core::QuestEventKind::stage,0x229E5,20,1,false},"Fallout4.esm",0},
      {{synth::core::QuestEventKind::stopped,0x229E5,0,0,true},"Fallout4.esm",5}}};
  const auto encode_quests=[&](const auto& owner,const auto& batch) {
      return synth::protocol_native::encode_context(owner,"save:fo4:001",13,actor,std::nullopt,{},
          {},std::nullopt,{}, {}, {}, std::nullopt, {}, {}, {}, {}, batch);
  };
  const auto quest_wire=synth::json::parse(encode_quests(quest_context,native_batch));
  const auto& quest_payload=synth::protocol_native::required(synth::protocol_native::required(quest_wire,"payload"),"quest_events");
  const auto& transitions=synth::protocol_native::required(quest_payload,"events").as_array();
  if(transitions.size()!=2 || synth::protocol_native::text(quest_payload,"batch_id")!="quest:1" ||
      synth::protocol_native::text(transitions[0],"form_id")!="0x000229E5" ||
      synth::protocol_native::integer(transitions[0],"stage")!=20 ||
      synth::protocol_native::integer(transitions[0],"item")!=1 ||
      synth::protocol_native::text(transitions[1],"kind")!="stopped" ||
      synth::protocol_native::integer(transitions[1],"visibility_sequence")!=5)
      throw std::runtime_error{"native quest scalars or ordering lost"};
  for(int invalid=0;invalid<13;++invalid) {
      auto owner=quest_context; auto batch=native_batch;
      if(invalid==0)owner.protocol_version=1;
      if(invalid==1)owner.runtime_variant="vr";
      if(invalid==2)owner.capabilities.clear();
      if(invalid==3)batch.batch_id="bad batch";
      if(invalid==4)batch.events.clear();
      if(invalid==5)batch.events.resize(33,native_batch.events[0]);
      if(invalid==6)batch.events[0].event.form_id=0;
      if(invalid==7)batch.events[0].event.failed=true;
      if(invalid==8)batch.events[0].visibility_sequence=13;
      if(invalid==9)batch.events[1].event.stage=1;
      if(invalid==10)batch.events[0].origin_plugin="../Fallout4.esm";
      if(invalid==11)batch.events[0].origin_plugin=".esm";
      if(invalid==12)batch.events[0].event.kind=static_cast<synth::core::QuestEventKind>(99);
      rejected=false;
      try{(void)encode_quests(owner,batch);}catch(const std::invalid_argument&){rejected=true;}
      if(!rejected)throw std::runtime_error{"invalid native quest batch accepted"};
  }
  auto maximum=native_batch;maximum.events.resize(32,native_batch.events[0]);
  (void)encode_quests(quest_context,maximum);
  const auto without=synth::json::parse(encode_quests(context,std::nullopt));
  if(synth::protocol_native::required(without,"payload").find("quest_events"))throw std::runtime_error{"legacy context gained native quests"};
  {
    auto control_context = context;
    using namespace synth::protocol_native;
    control_context.protocol_version = 2;
    control_context.context_sequence = 1;
    control_context.capabilities.push_back("control.menu");
    const auto turn = synth::json::parse(encode_input_text(control_context, "Hello", {"WHISPER", 2}));
    const auto& selection = required(required(turn, "payload"), "control");
    if (text(selection, "mode") != "WHISPER" || integer(selection, "model_slot") != 2)
      throw std::runtime_error{"control selection was not frozen into the turn"};
    bool bad{};
    try { (void)encode_input_text(control_context, "Hello", {"invalid", 5}); }
    catch (const std::invalid_argument&) { bad = true; }
    if (!bad) throw std::runtime_error{"invalid control selection accepted"};
    // Auto Chat is one closed mode value: an ordinary control object, never the native conversation intent.
    const auto autochat = required(synth::json::parse(encode_input_text(control_context, "Ask about the caravan", {"AUTOCHAT", 3})), "payload");
    closed_object(required(autochat, "control"), {"mode", "model_slot"});
    if (text(required(autochat, "control"), "mode") != "AUTOCHAT" || autochat.find("intent"))
      throw std::runtime_error{"Auto Chat selection was not frozen into the turn"};
    auto native_context = control_context;
    native_context.capabilities.insert(native_context.capabilities.end(), {"dialogue.turn_ownership", "dialogue.native_turn"});
    bad = false;
    try { (void)encode_input_text(native_context, "Hello", {"AUTOCHAT", 1}, TextIntent::conversation); }
    catch (const std::invalid_argument&) { bad = true; }
    if (!bad) throw std::runtime_error{"Auto Chat took the native conversation route"};
    control_context.context_sequence = 0;
    if (text(required(synth::json::parse(encode_control(control_context, "mode", "AUTOCHAT")), "payload"), "value") != "AUTOCHAT")
      throw std::runtime_error{"Auto Chat mode control was not exact"};
    const auto rpc = synth::json::parse(encode_control(control_context, "status", ""));
    if (integer(rpc, "context_sequence") != 0 || text(rpc, "type") != "control")
      throw std::runtime_error{"control RPC incorrectly owns a dialogue context"};
    // Everyone (dialogue.everyone): explicit paired top-level fields only for STANDARD/SHOUT; Normal adds no bytes.
    const auto rejects = [](auto&& encode) {
      try { (void)encode(); } catch (const std::invalid_argument&) { return true; }
      return false;
    };
    if (!rejects([&] { return encode_control(control_context, "audience", "everyone"); }))
      throw std::runtime_error{"audience control accepted without dialogue.everyone"};
    control_context.capabilities.push_back("dialogue.everyone");
    const auto audience_rpc = required(synth::json::parse(encode_control(control_context, "audience", "everyone")), "payload");
    if (text(audience_rpc, "setting") != "audience" || text(audience_rpc, "value") != "everyone" ||
        !rejects([&] { return encode_control(control_context, "audience", "all"); }))
      throw std::runtime_error{"audience control request was not exact"};
    control_context.context_sequence = 1;
    if (encode_input_text(control_context, "Hello", {"STANDARD", 1}) !=
        encode_input_text(control_context, "Hello", {"STANDARD", 1, AudienceIntent::normal, 0}))
      throw std::runtime_error{"Normal audience changed existing turn bytes"};
    const auto normal = required(synth::json::parse(encode_input_text(control_context, "Hello", {"STANDARD", 1})), "payload");
    if (normal.find("audience_intent") || normal.find("audience_reset_epoch"))
      throw std::runtime_error{"Normal turn gained audience fields"};
    const auto everyone = required(synth::json::parse(encode_input_text(control_context, "Hello",
        {"SHOUT", 1, AudienceIntent::everyone, 7})), "payload");
    closed_object(required(everyone, "control"), {"mode", "model_slot"});
    if (text(everyone, "audience_intent") != "everyone" || integer(everyone, "audience_reset_epoch") != 7)
      throw std::runtime_error{"Everyone audience was not frozen into the turn"};
    const Media voice{"media/" + std::string(64, 'b'), "audio/wav", std::string(64, 'b'), 8};
    if (integer(required(synth::json::parse(encode_input_audio(control_context, voice, {"STANDARD", 2, AudienceIntent::everyone, 0})),
        "payload"), "audience_reset_epoch") != 0)
      throw std::runtime_error{"Everyone voice turn lost its epoch"};
    for (const ControlSelection invalid : {ControlSelection{"WHISPER", 1, AudienceIntent::everyone, 1},
             ControlSelection{"CLOSE", 1, AudienceIntent::everyone, 1}, ControlSelection{"NARRATOR", 1, AudienceIntent::everyone, 1},
             ControlSelection{"AUTOCHAT", 1, AudienceIntent::everyone, 1},
             ControlSelection{"STANDARD", 1, AudienceIntent::everyone_unconfirmed, 1}, ControlSelection{"STANDARD", 1, AudienceIntent::normal, 2},
             ControlSelection{"", 1, AudienceIntent::everyone, 1}, ControlSelection{"STANDARD", 1, AudienceIntent::everyone, 9'007'199'254'740'992ULL}}) {
      if (!rejects([&] { return encode_input_text(control_context, "Hello", invalid); }) ||
          !rejects([&] { return encode_input_audio(control_context, voice, invalid); }))
        throw std::runtime_error{"invalid Everyone selection accepted"};
    }
    auto unnegotiated = control_context;
    std::erase(unnegotiated.capabilities, std::string{"dialogue.everyone"});
    if (!rejects([&] { return encode_input_text(unnegotiated, "Hello", {"STANDARD", 1, AudienceIntent::everyone, 1}); }))
      throw std::runtime_error{"Everyone encoded without dialogue.everyone"};
    // Acknowledged audience: an exact closed object on v2 status only.
    const auto status_line = [](std::uint64_t version, synth::json::Value audience) {
      auto fields = object({{"schema", "synth.response.line.v" + std::to_string(version)}, {"protocol_version", version},
          {"type", "status"}, {"line_id", "control:1:status"}, {"request_id", "control:1"}, {"turn_id", "settings:1"},
          {"generation", std::uint64_t{1}}, {"game", "fo4"}, {"runtime_variant", "flat"},
          {"payload", synth::json::Value{object({{"code", "control_state"}, {"detail", "STANDARD|1"}, {"control_audience", std::move(audience)}})}}});
      if (version == 2) fields.emplace_back("context_sequence", std::uint64_t{0});
      return synth::json::write(synth::json::Value{std::move(fields)});
    };
    const auto acknowledged = std::get<Status>(decode_line(status_line(2,
        synth::json::Value{object({{"intent", "everyone"}, {"reset_epoch", std::uint64_t{4}}})})).payload).control_audience;
    if (!acknowledged || !acknowledged->everyone || acknowledged->reset_epoch != 4)
      throw std::runtime_error{"control audience was not decoded"};
    for (auto malformed : {synth::json::Value{object({{"intent", "all"}, {"reset_epoch", std::uint64_t{1}}})},
             synth::json::Value{object({{"intent", "normal"}})},
             synth::json::Value{object({{"intent", "normal"}, {"reset_epoch", std::uint64_t{1}}, {"extra", true}})},
             synth::json::Value{object({{"intent", "normal"}, {"reset_epoch", std::int64_t{-1}}})}}) {
      if (!rejects([&] { return decode_line(status_line(2, malformed)); }))
        throw std::runtime_error{"malformed control audience accepted"};
    }
    if (!rejects([&] { return decode_line(status_line(1, synth::json::Value{object({{"intent", "normal"}, {"reset_epoch", std::uint64_t{0}}})})); }))
      throw std::runtime_error{"v1 status accepted a control audience"};
  }
  {
    // agents.deactivate.v1: manual_off activation source, init grant, and context_accepted deactivated_actors sync.
    using namespace synth::protocol_native;
    const auto rejects_bad = [](auto&& fn) {
      try { (void)fn(); return false; } catch (const std::exception&) { return true; }
    };
    const Identity preston{"0x0001A4D7", "Fallout4.esm", "save:fo4:001", "Preston Garvey", ""};
    EventContext v2_ctx{"session:flat:deact", "req-deact-1", "turn-deact-1", "flat", "0.1.0", "1.11.240", 7,
        {"agents.manage", "context.actor_identity", "agents.deactivate.v1"}, 2, 7};
    const auto manual_off_wire = encode_activate(v2_ctx, preston, "manual_off");
    const auto parsed = synth::json::parse(manual_off_wire);
    if (text(required(parsed, "payload"), "source") != "manual_off")
      throw std::runtime_error{"manual_off source was not encoded"};
    // Requires capability, v2, and bound context_sequence >= 1.
    auto no_cap = v2_ctx;
    std::erase(no_cap.capabilities, std::string{"agents.deactivate.v1"});
    if (!rejects_bad([&] { return encode_activate(no_cap, preston, "manual_off"); }))
      throw std::runtime_error{"manual_off encoded without agents.deactivate.v1"};
    auto unbound = v2_ctx;
    unbound.context_sequence = 0;
    if (!rejects_bad([&] { return encode_activate(unbound, preston, "manual_off"); }))
      throw std::runtime_error{"manual_off encoded without bound context_sequence"};
    auto v1_ctx = v2_ctx;
    v1_ctx.protocol_version = 1;
    if (!rejects_bad([&] { return encode_activate(v1_ctx, preston, "manual_off"); }))
      throw std::runtime_error{"v1 accepted manual_off"};
    // Init grant agents_deactivate: true.
    const auto make_status = [](std::string code, synth::json::Value::Object extra) {
      extra.insert(extra.begin(), {"code", std::move(code)});
      return synth::json::write(synth::json::Value{object({
          {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
          {"type", "status"}, {"line_id", "deact:1:status"}, {"request_id", "deact:1"}, {"turn_id", "turn:1"},
          {"generation", std::uint64_t{1}}, {"game", "fo4"}, {"runtime_variant", "flat"},
          {"context_sequence", std::uint64_t{0}}, {"payload", synth::json::Value{std::move(extra)}}})});
    };
    const auto init_st = std::get<Status>(decode_line(make_status("init_accepted", {{"agents_deactivate", true}})).payload);
    if (!init_st.agents_deactivate) throw std::runtime_error{"agents_deactivate init grant not decoded"};
    if (!rejects_bad([&] { return decode_line(make_status("init_accepted", {{"agents_deactivate", false}})); }))
      throw std::runtime_error{"agents_deactivate false accepted"};
    if (!rejects_bad([&] { return decode_line(make_status("context_accepted", {{"agents_deactivate", true}})); }))
      throw std::runtime_error{"agents_deactivate accepted on non-init status"};
    // context_accepted deactivated_actors sync.
    synth::json::Value::Array list;
    list.emplace_back(object({{"form_id", "0x0001A4D7"}, {"origin_plugin", "Fallout4.esm"},
        {"playthrough_id", "save:fo4:001"}, {"display_name", "Preston Garvey"}}));
    const auto ctx_st = std::get<Status>(decode_line(make_status("context_accepted",
        {{"deactivated_actors", synth::json::Value{list}}})).payload);
    if (!ctx_st.deactivated_actors || ctx_st.deactivated_actors->size() != 1 ||
        ctx_st.deactivated_actors->front().form_id != "0x0001A4D7")
      throw std::runtime_error{"deactivated_actors not decoded"};
    const auto empty_st = std::get<Status>(decode_line(make_status("context_accepted",
        {{"deactivated_actors", synth::json::Value{synth::json::Value::Array{}}}})).payload);
    if (!empty_st.deactivated_actors || !empty_st.deactivated_actors->empty())
      throw std::runtime_error{"empty deactivated_actors not decoded"};
    if (!rejects_bad([&] { return decode_line(make_status("init_accepted", {{"deactivated_actors", synth::json::Value{list}}})); }))
      throw std::runtime_error{"deactivated_actors accepted on init_accepted"};
    list.emplace_back(object({{"form_id", "0x0001A4D7"}, {"origin_plugin", "fallout4.esm"},
        {"playthrough_id", "save:fo4:001"}}));
    if (!rejects_bad([&] { return decode_line(make_status("context_accepted", {{"deactivated_actors", synth::json::Value{list}}})); }))
      throw std::runtime_error{"duplicate deactivated_actors accepted"};
  }
  // music.performance.v1: performer_role encoding, music_song/music_song_intro/music_performance decoding, capability gating.
  {
    using namespace synth::protocol_native;
    const auto rejects = [](auto&& fn) {
      try { (void)fn(); return false; } catch (const std::invalid_argument&) { return true; }
    };
    const Identity npc{"0x0001A4D7", "Fallout4.esm", "save:fo4:001", "Settler"};
    const Media wav{"media/" + std::string(64, 'a'), "audio/wav", std::string(64, 'a'), 44};
    EventContext ctx{"session:music", "req-m-1", "turn-m-1", "flat", "0.1.0", "1.11.240", 2,
        {"dialogue.text", "dialogue.audio", "dialogue.turn_ownership", "dialogue.rechat.ownership",
         "dialogue.rechat.scene", "music.performance.v1"}, 2, 7};

    // input_text with explicit performer_role and ControlSelection::performer_role.
    const auto txt_musician = synth::json::parse(encode_input_text(ctx, "Play a song.", {}, TextIntent::unmarked, false, nullptr, "musician"));
    if (text(required(txt_musician, "payload"), "performer_role") != "musician")
      throw std::runtime_error{"input_text performer_role musician missing"};
    ControlSelection sel; sel.performer_role = "other";
    const auto txt_other = synth::json::parse(encode_input_text(ctx, "Hello there.", sel));
    if (text(required(txt_other, "payload"), "performer_role") != "other")
      throw std::runtime_error{"input_text performer_role other from ControlSelection missing"};

    // input_audio on VR lane with performer_role.
    auto vr_ctx = ctx; vr_ctx.runtime_variant = "vr"; vr_ctx.runtime_version = "1.2.72";
    const auto aud = synth::json::parse(encode_input_audio(vr_ctx, wav, {}, {}, "other"));
    if (text(required(aud, "payload"), "performer_role") != "other")
      throw std::runtime_error{"input_audio VR performer_role missing"};

    // trigger bored and rechat with performer_role.
    const auto bored = synth::json::parse(encode_trigger(ctx, "bored", npc, std::nullopt, std::nullopt, std::nullopt,
        std::nullopt, std::nullopt, std::nullopt, std::nullopt, {}, "musician"));
    if (text(required(bored, "payload"), "performer_role") != "musician")
      throw std::runtime_error{"bored trigger performer_role missing"};
    const auto rechat = synth::json::parse(encode_trigger(ctx, "rechat", npc, std::nullopt, std::nullopt, std::nullopt,
        std::nullopt, std::nullopt, std::nullopt, RechatParent{"req-prev-1", "line-1", 8}, {}, "other"));
    if (text(required(rechat, "payload"), "performer_role") != "other")
      throw std::runtime_error{"rechat trigger performer_role missing"};

    // Capability gating, enum validation, bound context check, and trigger kind gating.
    auto no_cap = ctx;
    std::erase(no_cap.capabilities, std::string{"music.performance.v1"});
    if (!rejects([&] { return encode_input_text(no_cap, "Play", {}, TextIntent::unmarked, false, nullptr, "musician"); }))
      throw std::runtime_error{"performer_role encoded without music.performance.v1"};
    if (!rejects([&] { return encode_input_audio(no_cap, wav, {}, {}, "other"); }))
      throw std::runtime_error{"input_audio performer_role encoded without music.performance.v1"};
    if (!rejects([&] { return encode_trigger(no_cap, "bored", npc, std::nullopt, std::nullopt, std::nullopt,
        std::nullopt, std::nullopt, std::nullopt, std::nullopt, {}, "musician"); }))
      throw std::runtime_error{"bored performer_role encoded without music.performance.v1"};
    if (!rejects([&] { return encode_input_text(ctx, "Play", {}, TextIntent::unmarked, false, nullptr, "singer"); }))
      throw std::runtime_error{"invalid performer_role enum accepted"};
    auto unbound = ctx; unbound.context_sequence = 0;
    if (!rejects([&] { return encode_input_text(unbound, "Play", {}, TextIntent::unmarked, false, nullptr, "musician"); }))
      throw std::runtime_error{"performer_role accepted without bound context"};
    if (!rejects([&] { return encode_trigger(ctx, "combat_bark", npc, std::nullopt, std::nullopt, std::nullopt,
        std::nullopt, std::nullopt, std::nullopt, std::nullopt, {}, "musician"); }))
      throw std::runtime_error{"performer_role accepted on combat_bark trigger"};

    // Decode response_start, init status, and dialogue music markers.
    const auto make_line = [&](std::string type, synth::json::Value::Object payload, std::uint64_t seq) {
      return synth::json::write(synth::json::Value{object({
          {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}}, {"type", std::move(type)},
          {"line_id", "line-music-1"}, {"request_id", "req-m-1"}, {"turn_id", "turn-m-1"}, {"generation", std::uint64_t{2}},
          {"game", "fo4"}, {"runtime_variant", "vr"}, {"context_sequence", seq},
          {"payload", synth::json::Value{std::move(payload)}}})});
    };
    const auto start = std::get<Start>(decode_line(make_line("response_start",
        {{"server_version", "0.1.0"}, {"music_performance", true}}, 0)).payload);
    if (!start.music_performance) throw std::runtime_error{"response_start music_performance not decoded"};
    if (!rejects([&] { return decode_line(make_line("response_start", {{"server_version", "0.1.0"}, {"music_performance", false}}, 0)); }))
      throw std::runtime_error{"response_start music_performance=false accepted"};

    const auto st = std::get<Status>(decode_line(make_line("status",
        {{"code", "init_accepted"}, {"music_performance", true}}, 0)).payload);
    if (!st.music_performance) throw std::runtime_error{"status music_performance not decoded"};
    if (!rejects([&] { return decode_line(make_line("status", {{"code", "context_accepted"}, {"music_performance", true}}, 0)); }))
      throw std::runtime_error{"status music_performance accepted on non-init status"};

    auto speech_obj = object({
        {"schema", "synth.speech.v1"}, {"utterance_id", "utt-song-1"},
        {"cache_key", "0123456789abcdef0123456789abcdef"}, {"status", "ready"},
        {"deadline_ms", std::uint64_t{120000}}, {"media", media_value(wav)}});
    const auto intro_dlg = std::get<Dialogue>(decode_line(make_line("dialogue", {
        {"speaker", identity_value(npc)}, {"text", "Let me tune up."}, {"music_song_intro", true}}, 7)).payload);
    if (!intro_dlg.music_song_intro || intro_dlg.music_song)
      throw std::runtime_error{"music_song_intro not decoded"};
    const auto song_dlg = std::get<Dialogue>(decode_line(make_line("dialogue", {
        {"speaker", identity_value(npc)}, {"text", "Over the Commonwealth hills..."},
        {"speech", synth::json::Value{speech_obj}}, {"music_song", true}}, 7)).payload);
    if (!song_dlg.music_song || song_dlg.music_song_intro)
      throw std::runtime_error{"music_song not decoded"};

    // Reject malformed music dialogue markers.
    if (!rejects([&] { return decode_line(make_line("dialogue", {
        {"speaker", identity_value(npc)}, {"text", "Silent song"}, {"music_song", true}}, 7)); }))
      throw std::runtime_error{"music_song accepted without speech"};
    if (!rejects([&] { return decode_line(make_line("dialogue", {
        {"speaker", identity_value(npc)}, {"text", "Bad bool"},
        {"speech", synth::json::Value{speech_obj}}, {"music_song", false}}, 7)); }))
      throw std::runtime_error{"music_song=false accepted"};
    if (!rejects([&] { return decode_line(make_line("dialogue", {
        {"speaker", identity_value(npc)}, {"text", "Both flags"},
        {"speech", synth::json::Value{speech_obj}}, {"music_song_intro", true}, {"music_song", true}}, 7)); }))
      throw std::runtime_error{"both music_song_intro and music_song accepted on one line"};
  }
  {
    // A107-VR1: VR 128 vs 256 capability budgets, [VRContext] DetailEvents, VR detail world events codec,
    // VR action.sleep, VR action.bring_npc confirmation binding, and VR action_describe HMD capture.
    using namespace synth;
#if defined(_WIN32) || defined(SYNTH_TEST_CAPABILITIES)
    const auto has = [](const std::vector<std::string>& caps, std::string_view token) {
      return std::ranges::find(caps, token) != caps.end();
    };
    const auto unique_caps = [](const std::vector<std::string>& caps) {
      return std::set<std::string>(caps.begin(), caps.end()).size() == caps.size();
    };
    const auto vr_caps = [](std::size_t limit, bool detail = true, bool frik = true, bool use_pipvision = true,
                            bool bring_npc = true) {
      return client::ContextPublication::capabilities(
          core::RuntimeVariant::vr,
          /*rest_events*/ true, /*quest_events*/ true, /*actor_events*/ true, /*companion_comments*/ true,
          /*observed_dialogue*/ false, /*orders*/ true, /*trade_confirmation*/ true, /*reading_events*/ true,
          /*location_catalog*/ false, /*notify_wake*/ true, /*game_rpc*/ true, /*message_queue*/ true,
          /*runtime_actors*/ true, /*player_confirm*/ true, /*world_events*/ true, /*readable_notes*/ false,
          /*plugin_actions*/ true, /*paired_menu_routes*/ true, /*filler_ready*/ true, /*speech_gestures*/ false,
          /*use_pipvision*/ use_pipvision, /*name_targeting*/ false, /*background_places*/ false,
          /*capabilities_max*/ limit, /*drunk_stumbles*/ false,
          /*vr_equipment*/ true, /*vr_exchange*/ true, /*vr_wait*/ true, /*vr_npc_actions*/ true,
          /*vr_reading_text*/ true, /*vr_save_rollback*/ true, /*vr_combat_awareness*/ true,
          /*background_npcs*/ false, /*npc_views*/ false,
          /*vr_detail_events*/ detail, /*vr_frik*/ frik, /*vr_bring_npc*/ bring_npc);
    };

    const auto caps_128 = vr_caps(128);
    if (caps_128.size() > 128 || !unique_caps(caps_128))
      throw std::runtime_error{"VR 128-cap manifest overflowed or duplicated"};
    for (const auto* keep : {"protocol.capabilities_max.v1", "agents.deactivate.v1", "music.performance.v1",
                             "context.actor_factions"}) {
      if (!has(caps_128, keep)) throw std::runtime_error{std::string{"VR 128-cap dropped "} + keep};
    }
    for (const auto* tail : {"context.world_events.vr_detail.v1", "runtime.frik", "action.sleep",
                             "action.use_pipvision", "action.bring_npc"}) {
      if (has(caps_128, tail)) throw std::runtime_error{std::string{"VR 128-cap prematurely listed "} + tail};
    }

    const auto caps_256 = vr_caps(256);
    if (caps_256.size() > 256 || !unique_caps(caps_256))
      throw std::runtime_error{"VR 256-cap manifest overflowed or duplicated"};
    for (const auto* required_256 : {"protocol.capabilities_max.v1", "agents.deactivate.v1", "music.performance.v1",
                                     "context.actor_factions", "context.world_events.vr_detail.v1", "runtime.frik",
                                     "action.sleep", "action.use_pipvision", "action.bring_npc"}) {
      if (!has(caps_256, required_256)) throw std::runtime_error{std::string{"VR 256-cap missing "} + required_256};
    }
    for (const auto* flat_only : {"note.read.v1", "context.world_events.detail.v1", "context.world_events.perk.v1",
                                  "vision.place_background.v1"}) {
      if (has(caps_256, flat_only)) throw std::runtime_error{std::string{"VR 256-cap leaked flat token "} + flat_only};
    }
    const auto caps_256_off = vr_caps(256, false, false, false, false);
    for (const auto* gated : {"context.world_events.vr_detail.v1", "runtime.frik", "action.use_pipvision",
                              "action.bring_npc"}) {
      if (has(caps_256_off, gated)) throw std::runtime_error{std::string{"VR opt-in leaked when off: "} + gated};
    }
    if (!has(caps_256_off, "action.sleep"))
      throw std::runtime_error{"VR 256-cap action.sleep missing when vr_npc_actions is ready"};
#endif

    // [VRContext] DetailEvents defaults OFF and parses cleanly.
    const config::Config defaults{};
    if (defaults.vr_context.detail_events) throw std::runtime_error{"[VRContext] DetailEvents must default false"};
    if (!config::parse("[VRContext]\nDetailEvents=true\n").vr_context.detail_events)
      throw std::runtime_error{"[VRContext] DetailEvents=true failed to parse"};
    if (config::parse("[VRContext]\nDetailEvents=false\n").vr_context.detail_events)
      throw std::runtime_error{"[VRContext] DetailEvents=false parsed true"};

    // VR action.sleep preparation.
    if (!client::is_vr_npc_action("sleep") || client::is_vr_npc_action("take_held_item") ||
        client::is_vr_npc_action("interact_recipe"))
      throw std::runtime_error{"VR NPC action classification mismatch"};
    {
      core::CancellationSource session_tok{core::RuntimeGeneration::initial()};
      core::CancellationSource turn_tok{session_tok.token()};
      const auto now = core::SnapshotClock::now();
      const auto pose = core::WorldPose{{}, core::UnitVector3::from({1, 0, 0}), core::UnitVector3::from({0, 0, 1})};
      const core::ActorSnapshot player_snap{0x14, "Sole Survivor", {}, "Fallout4.esm", "save-vr-sleep"};
      const core::ActorSnapshot piper_snap{0x2F1F, "Piper", {}, "Fallout4.esm", "save-vr-sleep"};
      const core::RuntimeSnapshot vr_snap{core::Game::fallout4, core::RuntimeVariant::vr,
          session_tok.token().generation(), 5, now, pose, std::nullopt, std::nullopt, std::nullopt,
          player_snap, {piper_snap}, 100};
      const protocol_native::Action sleep_act{"action:vr_sleep", "idem:vr_sleep", "sleep", "action.sleep",
          {"0x00002F1F", "Fallout4.esm", "save-vr-sleep", "Piper"}, std::nullopt,
          json::Value{json::Value::Object{}}, 30000};
      const auto req = client::prepare_npc_action(vr_snap, sleep_act, turn_tok.token(), now + std::chrono::seconds{10});
      if (req.name != runtime::RuntimeActionName::sleep || req.actor.form_id != 0x2F1F)
        throw std::runtime_error{"VR sleep preparation mismatch"};

      // VR action.bring_npc confirmation binding.
      protocol_native::Action bring_act{"action:vr_bring", "idem:vr_bring", "bring_npc", "action.bring_npc",
          {"0x00000014", "Fallout4.esm", "save-vr-sleep", "Sole Survivor"},
          protocol_native::Identity{"0x00002F25", "Fallout4.esm", "save-vr-sleep", "Nick Valentine"},
          json::Value{json::Value::Object{{"target_name", "Nick Valentine"}}}, 60000};
      bring_act.confirmation = protocol_native::ActionConfirmation{"player_confirm", "Nick Valentine is brought to you."};
      const auto bound = actions::confirm::bind(vr_snap, bring_act);
      const auto bring_req = actions::confirm::request_for(bound, turn_tok.token(), now + std::chrono::seconds{30});
      if (!bring_req || bring_req->name != runtime::RuntimeActionName::bring_npc || bring_req->actor.form_id != 0x2F25)
        throw std::runtime_error{"VR bring_npc confirmation request mismatch"};
    }

    // VR detail world events wire encoding & vr_detail_events status decoding.
    {
      using namespace synth::protocol_native;
      EventContext vr_ctx{};
      vr_ctx.session_id = "session-vr-detail";
      vr_ctx.request_id = "req-vr-detail";
      vr_ctx.turn_id = "turn-vr-detail";
      vr_ctx.runtime_variant = "vr";
      vr_ctx.client_version = "0.1.0";
      vr_ctx.runtime_version = "1.2.72";
      vr_ctx.generation = 3;
      vr_ctx.protocol_version = 2;
      vr_ctx.capabilities = {"context.world_events", "context.world_events.vr.v1",
                             "context.world_events.activation.v1", "context.world_events.vr_detail.v1"};
      const Identity vr_player{"0x00000014", "Fallout4.esm", "save-vr-1", "Sole Survivor"};

      core::WorldEvent e_lock; e_lock.serial = 1; e_lock.kind = core::WorldEventKind::lock_picked;
      core::WorldEvent e_term; e_term.serial = 2; e_term.kind = core::WorldEventKind::terminal_hacked;
      e_term.object = core::WorldForm{0x6DE89, "Fallout4.esm", "Terminal"};
      core::WorldEvent e_craft; e_craft.serial = 3; e_craft.kind = core::WorldEventKind::items_crafted;
      e_craft.object = core::WorldForm{0x104E87, "Fallout4.esm", "Chemistry Station"};
      e_craft.items.push_back({{0x23736, "Fallout4.esm", "Stimpak"}, 2});
      core::WorldEvent e_build; e_build.serial = 4; e_build.kind = core::WorldEventKind::settlement_built;
      e_build.object = core::WorldForm{0x1F228, "Fallout4.esm", "Sanctuary Hills"};
      e_build.items.push_back({{0x1D6C2, "Fallout4.esm", "Wood Wall"}, 3});
      core::WorldEvent e_perk; e_perk.serial = 5; e_perk.kind = core::WorldEventKind::player_perk_gained;
      e_perk.object = core::WorldForm{0x4A0D7, "Fallout4.esm", "Gun Nut"}; e_perk.rank = 2;

      const std::vector<NativeWorldEvent> vr_batch{{e_lock, 100}, {e_term, 200}, {e_craft, 300}, {e_build, 400}, {e_perk, 500}};
      const auto encoded_vr = json::parse(encode_context(vr_ctx, "save-vr-1", 11, vr_player, std::nullopt, {}, {},
          std::nullopt, {}, {}, {}, std::nullopt, "complete", {}, {}, {}, std::nullopt, std::nullopt, std::nullopt,
          std::nullopt, std::nullopt, vr_batch));
      if (required(required(encoded_vr, "payload"), "world_events").as_array().size() != 5)
        throw std::runtime_error{"VR detail world events count mismatch"};

      const auto rejects = [](auto&& fn) {
        try { (void)fn(); return false; } catch (const std::invalid_argument&) { return true; }
      };
      auto no_detail_ctx = vr_ctx;
      no_detail_ctx.capabilities.pop_back();
      if (!rejects([&] {
        return encode_context(no_detail_ctx, "save-vr-1", 11, vr_player, std::nullopt, {}, {}, std::nullopt, {}, {}, {},
            std::nullopt, "complete", {}, {}, {}, std::nullopt, std::nullopt, std::nullopt, std::nullopt, std::nullopt,
            {{e_lock, 100}});
      })) throw std::runtime_error{"VR detail event accepted without context.world_events.vr_detail.v1"};

      core::WorldEvent e_cleared; e_cleared.serial = 6; e_cleared.kind = core::WorldEventKind::location_cleared;
      e_cleared.object = core::WorldForm{0x1F5BE, "Fallout4.esm", "Corvega"};
      if (!rejects([&] {
        return encode_context(no_detail_ctx, "save-vr-1", 11, vr_player, std::nullopt, {}, {}, std::nullopt, {}, {}, {},
            std::nullopt, "complete", {}, {}, {}, std::nullopt, std::nullopt, std::nullopt, std::nullopt, std::nullopt,
            {{e_cleared, 100}});
      })) throw std::runtime_error{"ungranted location_cleared accepted on VR"};

      const auto init_st = std::get<Status>(decode_line(
          "{\"schema\":\"synth.response.line.v2\",\"protocol_version\":2,\"type\":\"status\",\"line_id\":\"vr:st\","
          "\"request_id\":\"vr:req\",\"turn_id\":\"vr:turn\",\"generation\":3,\"game\":\"fo4\",\"runtime_variant\":\"vr\","
          "\"context_sequence\":0,\"payload\":{\"code\":\"init_accepted\",\"world_events\":true,"
          "\"activation_events\":true,\"vr_detail_events\":true,\"vr_quest_reactions\":true,\"capabilities_max\":256}}").payload);
      if (!init_st.vr_detail_events || !init_st.world_events || !init_st.vr_quest_reactions || init_st.capabilities_max != 256)
        throw std::runtime_error{"vr_detail_events/vr_quest_reactions status grant not decoded"};

      // VR action_describe visual capture with hmd perspective.
      vr_ctx.context_sequence = 4;
      const Media jpg{"media/" + std::string(64, 'a'), "image/jpeg", std::string(64, 'a'), 2048};
      const WorldState world{"Diamond City", "", "Commonwealth", "Clear", false, 1000};
      const Identity piper{"0x00002F1F", "Fallout4.esm", "save-vr-1", "Piper"};
      const auto vis = json::parse(encode_visual_capture(vr_ctx, "cap-vr-1", "action_describe", "hmd", jpg, world,
          piper, {}, "action:vr_pipvision_1"));
      if (text(vis, "runtime_variant") != "vr" || text(vis, "perspective") != "hmd" ||
          text(vis, "action_id") != "action:vr_pipvision_1")
        throw std::runtime_error{"VR action_describe visual capture encoding mismatch"};
    }
  }
  {
    // A107-VR2: Deep VR Parity Unlocks (128 vs 256 capability tail discipline, [VRContext] defaults & parsing,
    // VR terminal/holotape reading, VR illness/addiction/pickup/discovery/cleared world events, VR location catalog,
    // VR quest_updated reactions & context::tracked_quest_changed, VR npc_hypnosis, VR drunk_until_ticks).
    using namespace synth;
#if defined(_WIN32) || defined(SYNTH_TEST_CAPABILITIES)
    const auto has = [](const std::vector<std::string>& caps, std::string_view token) {
      return std::ranges::find(caps, token) != caps.end();
    };
    const auto unique_caps = [](const std::vector<std::string>& caps) {
      return std::set<std::string>(caps.begin(), caps.end()).size() == caps.size();
    };
    const auto vr2_caps = [](std::size_t limit, bool opt_in = true) {
      return client::ContextPublication::capabilities(
          core::RuntimeVariant::vr,
          /*rest_events*/ true, /*quest_events*/ true, /*actor_events*/ true, /*companion_comments*/ true,
          /*observed_dialogue*/ false, /*orders*/ true, /*trade_confirmation*/ true, /*reading_events*/ true,
          /*location_catalog*/ opt_in, /*notify_wake*/ true, /*game_rpc*/ true, /*message_queue*/ true,
          /*runtime_actors*/ true, /*player_confirm*/ true, /*world_events*/ true, /*readable_notes*/ false,
          /*plugin_actions*/ true, /*paired_menu_routes*/ true, /*filler_ready*/ true, /*speech_gestures*/ false,
          /*use_pipvision*/ opt_in, /*name_targeting*/ false, /*background_places*/ false,
          /*capabilities_max*/ limit, /*drunk_stumbles*/ false,
          /*vr_equipment*/ true, /*vr_exchange*/ true, /*vr_wait*/ true, /*vr_npc_actions*/ true,
          /*vr_reading_text*/ true, /*vr_save_rollback*/ true, /*vr_combat_awareness*/ true,
          /*background_npcs*/ false, /*npc_views*/ false,
          /*vr_detail_events*/ opt_in, /*vr_frik*/ opt_in, /*vr_bring_npc*/ opt_in,
          /*vr_drunk_stumble*/ opt_in, /*vr_quest_reactions*/ opt_in, /*vr_hypnosis*/ opt_in,
          /*vr_pickup_events*/ opt_in, /*vr_discovery_events*/ opt_in);
    };

    const auto caps_128 = vr2_caps(128, true);
    if (caps_128.size() > 128 || !unique_caps(caps_128))
      throw std::runtime_error{"A107-VR2 128-cap manifest overflowed or duplicated"};
    for (const auto* keep : {"protocol.capabilities_max.v1", "agents.deactivate.v1", "music.performance.v1",
                             "context.actor_factions"}) {
      if (!has(caps_128, keep)) throw std::runtime_error{std::string{"A107-VR2 128-cap dropped "} + keep};
    }
    for (const auto* tail : {"world.location_catalog", "context.world_events.discovery.v1",
                             "context.pickup_minimum.v1", "npc.drunk_stumble.v1",
                             "dialogue.quest_reactions", "npc.hypnosis.v1"}) {
      if (has(caps_128, tail)) throw std::runtime_error{std::string{"A107-VR2 128-cap prematurely listed "} + tail};
    }

    const auto caps_256 = vr2_caps(256, true);
    if (caps_256.size() > 256 || !unique_caps(caps_256))
      throw std::runtime_error{"A107-VR2 256-cap manifest overflowed or duplicated"};
    for (const auto* req : {"protocol.capabilities_max.v1", "agents.deactivate.v1", "music.performance.v1",
                            "context.actor_factions", "world.location_catalog", "context.world_events.discovery.v1",
                            "context.pickup_minimum.v1", "npc.drunk_stumble.v1",
                            "dialogue.quest_reactions", "npc.hypnosis.v1"}) {
      if (!has(caps_256, req)) throw std::runtime_error{std::string{"A107-VR2 256-cap missing "} + req};
    }
    for (const auto* flat_only : {"note.read.v1", "context.world_events.detail.v1", "context.world_events.detail.v3",
                                  "context.world_events.illness.v1", "context.quest_tracking",
                                  "speech.gesture.v1", "vision.npc_background.v1"}) {
      if (has(caps_256, flat_only)) throw std::runtime_error{std::string{"A107-VR2 256-cap leaked flat token "} + flat_only};
    }

    const auto caps_256_off = vr2_caps(256, false);
    for (const auto* gated : {"world.location_catalog", "context.world_events.discovery.v1",
                              "context.pickup_minimum.v1", "npc.drunk_stumble.v1",
                              "dialogue.quest_reactions", "npc.hypnosis.v1"}) {
      if (has(caps_256_off, gated)) throw std::runtime_error{std::string{"A107-VR2 opt-in leaked when off: "} + gated};
    }
#endif

    // Every new [VRContext] switch defaults OFF and parses cleanly.
    const config::Config defaults{};
    if (defaults.vr_context.perception_scan || defaults.vr_context.location_catalog ||
        defaults.vr_context.drunk_stumble || defaults.vr_context.quest_reactions ||
        defaults.vr_context.hypnosis)
      throw std::runtime_error{"A107-VR2 [VRContext] switches must default false"};
    const auto parsed = config::parse(
        "[VRContext]\nPerceptionScan=true\nLocationCatalog=true\nDrunkStumble=true\n"
        "QuestReactions=true\nHypnosis=true\n");
    if (!parsed.vr_context.perception_scan || !parsed.vr_context.location_catalog ||
        !parsed.vr_context.drunk_stumble || !parsed.vr_context.quest_reactions ||
        !parsed.vr_context.hypnosis)
      throw std::runtime_error{"A107-VR2 [VRContext] switches failed to parse true"};

    // VR quest reaction change detection (vr_journal.v2 active == true && active_objectives >= 1 on stage transition).
    {
      core::QuestSnapshot q1{0x1CC2A, "Fallout4.esm", "Out of Time", "MQ102", 10, 1, {}, "partial", std::nullopt,
          core::VrQuestJournal{true, {{10, "displayed"}}}};
      core::QuestSnapshot q2 = q1;
      q2.current_stage = 20;
      q2.vr_journal = core::VrQuestJournal{true, {{20, "displayed"}}};
      const context::QuestObservation prev_obs{core::RuntimeVariant::vr, core::RuntimeGeneration::initial(),
          "save-vr-1", "partial", {q1}};
      const context::QuestObservation next_obs{core::RuntimeVariant::vr, core::RuntimeGeneration::initial(),
          "save-vr-1", "partial", {q2}};
      if (!context::tracked_quest_changed(prev_obs, next_obs))
        throw std::runtime_error{"VR stage transition with active vr_journal was not detected"};
      if (context::tracked_quest_changed(prev_obs, prev_obs))
        throw std::runtime_error{"VR unchanged stage falsely triggered quest change"};
      auto q2_inactive = q2;
      q2_inactive.vr_journal->active = false;
      const context::QuestObservation inactive_obs{core::RuntimeVariant::vr, core::RuntimeGeneration::initial(),
          "save-vr-1", "partial", {q2_inactive}};
      if (context::tracked_quest_changed(prev_obs, inactive_obs))
        throw std::runtime_error{"VR inactive vr_journal falsely triggered quest change"};
    }

    // VR codec round-trips for all A107-VR2 wire shapes.
    {
      using namespace synth::protocol_native;
      const auto rejects = [](auto&& fn) {
        try { (void)fn(); return false; } catch (const std::invalid_argument&) { return true; }
      };
      const Identity vr_player{"0x00000014", "Fallout4.esm", "save-vr-2", "Sole Survivor"};
      const Identity piper{"0x00002F1F", "Fallout4.esm", "save-vr-2", "Piper"};

      // 1) VR terminal & holotape reading events under context.vr_reading_text.v1.
      EventContext read_ctx{"session-vr-read", "req-vr-read", "turn-vr-read", "vr", "0.1.0", "1.2.72", 3,
          {"context.vr_reading_text.v1"}, 2, 0};
      core::ReadingEvent term_read;
      term_read.serial = 10; term_read.kind = core::ReadingKind::terminal;
      term_read.form_id = 0x6DE89; term_read.origin_plugin = "Fallout4.esm";
      term_read.title = "Overseer Log"; term_read.text = "Systems nominal.";
      const auto enc_term = json::parse(encode_context(read_ctx, "save-vr-2", 1, vr_player, std::nullopt, {}, {},
          std::nullopt, {}, {}, {}, std::nullopt, "complete", {}, {}, {}, std::nullopt, std::nullopt, std::nullopt,
          std::nullopt, NativeReadingEvent{term_read, 120}));
      if (text(required(required(enc_term, "payload"), "reading_event"), "kind") != "terminal")
        throw std::runtime_error{"VR terminal reading failed to encode"};
      core::ReadingEvent holo_read;
      holo_read.serial = 11; holo_read.kind = core::ReadingKind::holotape;
      holo_read.form_id = 0x22B5B; holo_read.origin_plugin = "Fallout4.esm";
      holo_read.title = "Hi Honey!";
      const auto enc_holo = json::parse(encode_context(read_ctx, "save-vr-2", 2, vr_player, std::nullopt, {}, {},
          std::nullopt, {}, {}, {}, std::nullopt, "complete", {}, {}, {}, std::nullopt, std::nullopt, std::nullopt,
          std::nullopt, NativeReadingEvent{holo_read, 150}));
      if (text(required(required(enc_holo, "payload"), "reading_event"), "kind") != "holotape")
        throw std::runtime_error{"VR holotape reading failed to encode"};

      // 2) VR illness, addiction, pickup, discovery, cleared world events.
      EventContext we_ctx{"session-vr-we", "req-vr-we", "turn-vr-we", "vr", "0.1.0", "1.2.72", 3,
          {"context.world_events", "context.world_events.vr.v1", "context.world_events.activation.v1",
           "context.world_events.vr_detail.v1", "context.world_events.discovery.v1"}, 2, 0};
      core::WorldEvent e_ill; e_ill.serial = 21; e_ill.kind = core::WorldEventKind::player_illness;
      e_ill.object = core::WorldForm{0x8B4, "Fallout4.esm", "Infection"};
      core::WorldEvent e_add; e_add.serial = 22; e_add.kind = core::WorldEventKind::player_addicted;
      e_add.object = core::WorldForm{0x366C0, "Fallout4.esm", "Jet Addiction"};
      core::WorldEvent e_pick; e_pick.serial = 23; e_pick.kind = core::WorldEventKind::item_picked_up;
      e_pick.object = core::WorldForm{0x23736, "Fallout4.esm", "Stimpak"}; e_pick.count = 2;
      core::WorldEvent e_disc; e_disc.serial = 24; e_disc.kind = core::WorldEventKind::location_discovered;
      e_disc.object = core::WorldForm{0x1F228, "Fallout4.esm", "Sanctuary Hills"};
      core::WorldEvent e_clr; e_clr.serial = 25; e_clr.kind = core::WorldEventKind::location_cleared;
      e_clr.object = core::WorldForm{0x1F5BE, "Fallout4.esm", "Corvega Assembly Plant"};
      const auto enc_we = json::parse(encode_context(we_ctx, "save-vr-2", 3, vr_player, std::nullopt, {}, {},
          std::nullopt, {}, {}, {}, std::nullopt, "complete", {}, {}, {}, std::nullopt, std::nullopt, std::nullopt,
          std::nullopt, std::nullopt, {{e_ill, 100}, {e_add, 120}, {e_pick, 140}, {e_disc, 160}, {e_clr, 180}}));
      if (required(required(enc_we, "payload"), "world_events").as_array().size() != 5)
        throw std::runtime_error{"VR parity world events count mismatch"};

      // Teammate item_picked_up (with actor) must be rejected on VR.
      auto bad_pick = e_pick;
      bad_pick.actor = core::WorldForm{0x2F1F, "Fallout4.esm", "Piper"};
      if (!rejects([&] {
        return encode_context(we_ctx, "save-vr-2", 4, vr_player, std::nullopt, {}, {}, std::nullopt, {}, {}, {},
            std::nullopt, "complete", {}, {}, {}, std::nullopt, std::nullopt, std::nullopt, std::nullopt, std::nullopt,
            {{bad_pick, 100}});
      })) throw std::runtime_error{"VR teammate item_picked_up was not rejected"};

      // 3) VR quest_updated trigger encoding.
      EventContext qr_ctx{"session-vr-qr", "req-vr-qr", "turn-vr-qr", "vr", "0.1.0", "1.2.72", 3,
          {"context.vr_quest_stage.v1", "context.vr_journal.v1", "context.vr_journal.v2", "dialogue.quest_reactions"}, 2, 4};
      const auto enc_qr = json::parse(encode_trigger(qr_ctx, "quest_updated", piper, std::nullopt, std::nullopt,
          std::nullopt, std::nullopt, std::uint64_t{3}));
      if (text(required(enc_qr, "payload"), "kind") != "quest_updated")
        throw std::runtime_error{"VR quest_updated trigger failed to encode"};

      // 4) VR npc_hypnosis apply & undo encoding.
      EventContext hyp_ctx{"session-vr-hyp", "req-vr-hyp", "turn-vr-hyp", "vr", "0.1.0", "1.2.72", 3,
          {"dialogue.text", "npc.hypnosis.v1"}, 2, 5};
      const auto enc_hyp = json::parse(encode_npc_hypnosis(hyp_ctx, piper, "Speak softly.", std::nullopt));
      if (text(required(enc_hyp, "payload"), "action") != "apply")
        throw std::runtime_error{"VR npc_hypnosis apply failed to encode"};
      const auto enc_undo = json::parse(encode_npc_hypnosis(hyp_ctx, piper, {}, NpcHypnosisUndo{9, 9}));
      if (text(required(enc_undo, "payload"), "action") != "undo")
        throw std::runtime_error{"VR npc_hypnosis undo failed to encode"};

      // 5) VR drunk_until_ticks dialogue decoding.
      const auto vr_drunk_line = decode_line(
          "{\"schema\":\"synth.response.line.v2\",\"protocol_version\":2,\"type\":\"dialogue\",\"line_id\":\"vr:d1\","
          "\"request_id\":\"vr:r1\",\"turn_id\":\"vr:t1\",\"generation\":3,\"game\":\"fo4\",\"runtime_variant\":\"vr\","
          "\"context_sequence\":7,\"payload\":{\"speaker\":{\"form_id\":\"0x00002F1F\",\"origin_plugin\":\"Fallout4.esm\","
          "\"playthrough_id\":\"save-vr-2\",\"display_name\":\"Piper\"},\"text\":\"Whoa there.\","
          "\"drunk_until_ticks\":1500000}}");
      if (std::get<Dialogue>(vr_drunk_line.payload).drunk_until_ticks != 1500000ULL)
        throw std::runtime_error{"VR dialogue drunk_until_ticks not decoded"};

      // 6) Server-resolved facial expression and action_feedback decoding (Flat + VR, additive & backwards-compatible).
      const auto expr_line = decode_line(
          "{\"schema\":\"synth.response.line.v2\",\"protocol_version\":2,\"type\":\"dialogue\",\"line_id\":\"flat:d2\","
          "\"request_id\":\"flat:r2\",\"turn_id\":\"flat:t2\",\"generation\":3,\"game\":\"fo4\",\"runtime_variant\":\"flat\","
          "\"context_sequence\":7,\"payload\":{\"speaker\":{\"form_id\":\"0x00002F1F\",\"origin_plugin\":\"Fallout4.esm\","
          "\"playthrough_id\":\"save-1\",\"display_name\":\"Piper\"},\"text\":\"Cheers!\","
          "\"expression\":{\"name\":\"DialogueHappy\",\"emotion\":\"happy\",\"intensity\":0.66,\"strength\":0.8,\"clear_on_end\":true},"
          "\"action_feedback\":\"item_missing\",\"action_feedback_item\":\"Nuka-Cola\"}}");
      const auto& expr_dialogue = std::get<Dialogue>(expr_line.payload);
      if (!expr_dialogue.expression || expr_dialogue.expression->emotion != "happy" ||
          expr_dialogue.expression->name != "DialogueHappy" || !expr_dialogue.expression->clear_on_end ||
          expr_dialogue.action_feedback != "item_missing" || expr_dialogue.action_feedback_item != "Nuka-Cola")
        throw std::runtime_error{"dialogue expression or action_feedback not decoded"};
      // Reject malformed expression and mismatched action_feedback_item.
      const auto bad_line = [](std::string_view raw) {
        try { (void)decode_line(raw); return false; } catch (const std::invalid_argument&) { return true; }
      };
      if (!bad_line(
          "{\"schema\":\"synth.response.line.v2\",\"protocol_version\":2,\"type\":\"dialogue\",\"line_id\":\"flat:d3\","
          "\"request_id\":\"flat:r3\",\"turn_id\":\"flat:t3\",\"generation\":3,\"game\":\"fo4\",\"runtime_variant\":\"flat\","
          "\"context_sequence\":7,\"payload\":{\"speaker\":{\"form_id\":\"0x00002F1F\",\"origin_plugin\":\"Fallout4.esm\","
          "\"playthrough_id\":\"save-1\",\"display_name\":\"Piper\"},\"text\":\"Nope.\","
          "\"action_feedback\":\"unclear\",\"action_feedback_item\":\"Nuka-Cola\"}}"))
        throw std::runtime_error{"action_feedback_item without item_missing was accepted"};
      if (!bad_line(
          "{\"schema\":\"synth.response.line.v2\",\"protocol_version\":2,\"type\":\"dialogue\",\"line_id\":\"flat:d4\","
          "\"request_id\":\"flat:r4\",\"turn_id\":\"flat:t4\",\"generation\":3,\"game\":\"fo4\",\"runtime_variant\":\"flat\","
          "\"context_sequence\":7,\"payload\":{\"speaker\":{\"form_id\":\"0x00002F1F\",\"origin_plugin\":\"Fallout4.esm\","
          "\"playthrough_id\":\"save-1\",\"display_name\":\"Piper\"},\"text\":\"Nope.\","
          "\"expression\":{\"emotion\":\"ecstatic\",\"strength\":0.8,\"clear_on_end\":true}}}"))
        throw std::runtime_error{"unknown dialogue expression emotion was accepted"};
    }
  }
  std::cout<<"protocol native tests passed\n"; return 0;
 }catch(const std::exception& e){std::cerr<<e.what()<<'\n';return 1;}
}
