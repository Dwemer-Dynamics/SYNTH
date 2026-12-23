# SYNTH server documentation index

Where to find the current notes for each part of the server, and the source and tests behind
them. This index only points to existing documents. Status and open checks stay in
[HANDOFF.md](HANDOFF.md) and [ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md); an HTTP or PHPUnit check
is never in-game evidence.

## Start here

- [README](../README.md): topology, install, configuration, tests and release audit.
- [CONTRIBUTING](../CONTRIBUTING.md): branches, rules, code and comment conventions, PR checks.
- [AGENTS](../AGENTS.md): engineering and data-safety rules.
- [HANDOFF.md](HANDOFF.md): current source, runtime topology, deferred work.
- [SERVER-FILE-LAYOUT.md](SERVER-FILE-LAYOUT.md): which folder owns what, in the chevo layout; package order in [PLAN.md](../PLAN.md).
- [REQUEST-BOUNDARY.md](REQUEST-BOUNDARY.md): what the web can reach (deny by default), and why each path is allowed.
- [MCP-ADAPTER.md](MCP-ADAPTER.md): let a local AI agent read and edit SYNTH data over MCP (`/api/v1/mcp`, off by default, `bin/mcp-access.php`).
- [LLM-REQUEST-LOG.md](LLM-REQUEST-LOG.md): the replayable log of LLM requests (`core_llm_request_log`), its redaction, retention and `bin/llm-request-log.php`, and the log of speech, transcription and vision requests (`core_media_request_log`).
- [PROTOCOL.md](PROTOCOL.md) and [protocol/README.md](../../protocol/README.md): the wire contract
  shared with the SYNTH client.
- [NPC-BIOGRAPHY-REPAIR.md](NPC-BIOGRAPHY-REPAIR.md): authored layout, guarded existing-profile repair and runtime SPECIAL ownership.

## Components

Paths are relative to the repository root. Tests are in `tests/<Area>/` unless shown
otherwise. "Nearest tests" are suites that exercise that code; they do not prove the whole
feature. R04 (2026-12-09) cut the server tests to a small core suite (list in
[SERVER-FILE-LAYOUT.md](SERVER-FILE-LAYOUT.md#tests)); test names in feature notes,
[ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md) and [FEATURE-PARITY-MATRIX.md](FEATURE-PARITY-MATRIX.md)
record the coverage when that work was done, not current coverage. "No dedicated note" means the behavior is described only in the handoff, matrix or
source comments.

| Component | Notes | Source entry points | Nearest tests |
|---|---|---|---|
| Ingress and protocol | [PROTOCOL.md](PROTOCOL.md), [json-data-transfer-audit.md](json-data-transfer-audit.md) | `main.php`, `managers/ListenerManager/Native/synth_ingress.php`, `managers/MessageHandler/Native/synth_protocol_state.php`, `protocol/` | `JsonSchemaCatalogTest`, CI protocol manifest check |
| Stored general settings (Doctrine read pilot) | [DOCTRINE-SETTINGS-PILOT.md](DOCTRINE-SETTINGS-PILOT.md) | `core/dbmanager/repositories/SettingsRepository.php`, `core/dbmanager/SharedSessionDriver.php`, `composer.json` | None (removed in R04) |
| Scoped settings (design only) | [CONFIG-SCOPES.md](CONFIG-SCOPES.md) | No code yet; replaces `synth.general_settings` readers and the profile/NPC override loaders | None yet |
| Native v2 dialogue (`/talk`, speech receipts) | No dedicated note; [HANDOFF.md](HANDOFF.md), [ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md) | `api/v2/routes.php`, `api/v2/dispatch.php`, `bootstrap.php`, `managers/`, `core/`, `drivers/` | `WireFixtureReplayTest` |
| Legacy dialogue pipeline | [FEATURE-PARITY-MATRIX.md](FEATURE-PARITY-MATRIX.md), [MIGRATION-SOURCE-AUDIT.md](MIGRATION-SOURCE-AUDIT.md) | `api/v2/pipeline.php`, `managers/*/Native/`, `drivers/llm/` | None (removed in R04) |
| Characters and authored content | [FALLOUT-CONTENT.md](FALLOUT-CONTENT.md), [FALLOUT-CATALOGUE-SQL.md](FALLOUT-CATALOGUE-SQL.md), [CATALOG-PIPELINE.md](CATALOG-PIPELINE.md), [CHARACTER-COMPLETION.md](CHARACTER-COMPLETION.md), [NATIVE-NPC-PROFILE-OWNERSHIP.md](NATIVE-NPC-PROFILE-OWNERSHIP.md), [OBSERVED-EQUIPMENT.md](OBSERVED-EQUIPMENT.md) | `managers/WorldKnowledgeManager/Fallout/fallout_catalogue_sql.php`, `managers/WorldKnowledgeManager/Fallout/fallout_content_pack.php`, `workers/Profiles/Native/synth_profile_jobs.php`, `core/dbmanager/Characters/NpcMaster.php`, `tools/build-fallout-content-sql.py`, `tools/catalog-sources/` | None (removed in R04) |
| Location ancestry | [LOCATION-ANCESTRY.md](LOCATION-ANCESTRY.md) | `managers/ListenerManager/Native/synth_location.php`, `managers/ListenerManager/Native/synth_ingress.php`, `managers/MessageHandler/Native/response.php` | None (removed in R04) |
| Location catalog (stored; sync verdict at init; place and nearby prompt lines) | [LOCATION-CATALOG.md](LOCATION-CATALOG.md) | `managers/LocationManager/`, `api/v2/dispatch.php`, `protocol/v2/schemas/location-catalog.schema.json` | `JsonSchemaCatalogTest` |
| World knowledge and quests | [WORLDKNOWLEDGE-PARITY-V1.md](WORLDKNOWLEDGE-PARITY-V1.md), [LORE-ACCURACY.md](LORE-ACCURACY.md), [QUEST-AWARE-KNOWLEDGE.md](QUEST-AWARE-KNOWLEDGE.md), [QUEST-REACTIONS.md](QUEST-REACTIONS.md) | `managers/WorldKnowledgeManager/`, `managers/QuestManager/Native/quest_knowledge.php`, `managers/QuestManager/Native/quest_access.php`, `managers/QuestManager/Native/quest_reaction.php` | None (removed in R04) |
| Memory and middle-term narrative | [NATIVE-MEMORY-RECOVERY.md](NATIVE-MEMORY-RECOVERY.md), [NATIVE-MIDDLETERM-MIGRATION.md](NATIVE-MIDDLETERM-MIGRATION.md) | `managers/MemoryManager/`, `workers/Memory/`, `workers/Legacy/processors/native_memory/`, `workers/Legacy/processors/middleterm/` | None (removed in R04) |
| Relationships | [NATIVE-RELATIONSHIP-MIGRATION.md](NATIVE-RELATIONSHIP-MIGRATION.md), [AUTHORED-RELATIONSHIPS.md](AUTHORED-RELATIONSHIPS.md) (design, flagged prompt read) | `managers/Relationships/`, `workers/Relationships/`, `managers/Relationships/AuthoredRelationships.php`, `workers/Relationships/relationship_worker.php` | None (removed in R04) |
| Auto Chat (generated player line) | [AUTO-CHAT.md](AUTO-CHAT.md) | `managers/Conversation/Rechat/synth_autochat.php`, `managers/Conversation/Rechat/synth_player_rewrite.php`, `drivers/llm/PlayerRewriteDriver.php`, `api/v2/pipeline.php`, `managers/TtsStudio/Native/player_tts.php` | None (removed in R04) |
| Readable paper notes (private until shared; read aloud by the recipient) | [READABLE-NOTES.md](READABLE-NOTES.md), [READING-EVENTS.md](READING-EVENTS.md) | `managers/ReadingManager/`, `core/dbmanager/dao/ReadableNoteDao.php`, `protocol/v2/schemas/note.schema.json` | `JsonSchemaCatalogTest` |
| Audiences (Whisper, Close, Everyone) | [WHISPER-CLOSE-AUDIENCE.md](WHISPER-CLOSE-AUDIENCE.md), [EVERYONE-AUDIENCE.md](EVERYONE-AUDIENCE.md) | `managers/ContextManager/Native/synth_control.php`, `managers/ContextManager/Native/synth_audience_control.php`, `ui/api/audience_control.php`, `managers/Conversation/Rechat/synth_rechat_routes.php` | `JsonSchemaCatalogTest` |
| Rechat and idle exchanges | [NATIVE-RECHAT-OWNERSHIP.md](NATIVE-RECHAT-OWNERSHIP.md) | `managers/Conversation/Rechat/` | None (removed in R04) |
| Diaries | [NATIVE-DIARY-MIGRATION.md](NATIVE-DIARY-MIGRATION.md), [NATIVE-DIARY-INSPECTION.md](NATIVE-DIARY-INSPECTION.md) | `managers/MemoryManager/Native/synth_diary_*.php`, `ui/diaries.php`, `/ui/?section=roleplay&tab=diaries` | None (removed in R04) |
| Companion orders | [COMPANION-ORDERS.md](COMPANION-ORDERS.md) | `managers/ActionsManager/CompanionOrders.php` | None (removed in R04) |
| Actions, holds and combat | [JEV-ACTIONS.md](JEV-ACTIONS.md), [CONFIRMED-TRADE.md](CONFIRMED-TRADE.md), [TWO-STEP-ACTIONS.md](TWO-STEP-ACTIONS.md), [CONVERSATION-HOLDS.md](CONVERSATION-HOLDS.md), [COMBAT-TARGETS.md](COMBAT-TARGETS.md) | `managers/ActionsManager/Native/functions.php`, `lib/core/action_catalog.php`, `managers/ActionsManager/Native/synth_wait_actions.php`, `managers/ActionsManager/Native/synth_jev_actions.php`, `managers/ActionsManager/TwoStepActions.php`, `managers/ActionsManager/Native/synth_attack_actions.php`, `managers/ActionsManager/Native/synth_combat_target.php` | `ActionRegistryTest` |
| Follower errands (social tasks) | No dedicated note; [HANDOFF.md](HANDOFF.md#saved-follower-conversation-tasks-candidate) | `managers/ActionsManager/Native/synth_social_tasks.php`, `managers/ActionsManager/Native/synth_social_contract.php` | None (removed in R04) |
| Speech (TTS, STT, voices) | [VOICE-CLONING.md](VOICE-CLONING.md), [CURATED-VOICE-CATALOG.md](CURATED-VOICE-CATALOG.md), [INWORLD-VOICE-REPAIR.md](INWORLD-VOICE-REPAIR.md), [CARTESIA-PROSODY.md](CARTESIA-PROSODY.md) | `drivers/tts/`, `drivers/stt/`, `drivers/stt/Native/synth_stt_pipeline.php`, `workers/Speech/tts_worker.php`, `vsx.php`, `managers/TtsStudio/`, `api/v1/voice/` | None (removed in R04) |
| Background processor and health | [HANDOFF.md](HANDOFF.md#runtime-topology), [HEALTH-CHECKS.md](HEALTH-CHECKS.md) | `workers/Legacy/manager.php`, `bin/synth-services.sh`, `workers/Supervisor/Native/background_processor.php`, `health.php`, `managers/ServerStatus/`, `ui/system_health.php` | None (removed in R04) |
| Database schema redesign (design only) | [SCHEMA-REDESIGN.md](SCHEMA-REDESIGN.md) | none yet; proposed `core/entities/{base,system}`, `core/dbmanager/dao/` | none yet |
| Database schema and migrations | [SCHEMA-MIGRATIONS.md](SCHEMA-MIGRATIONS.md), [CONTRIBUTING](../CONTRIBUTING.md#rules), [HANDOFF.md](HANDOFF.md#fresh-install) | `core/dbmanager/SchemaMigrations.php`, `core/dbmanager/migrations/` (fresh install: `Version20261117000000.fresh.sql`), `data/database_default.sql` (legacy fixture and reset command), `tools/bootstrap-database.php`, `tools/schema-check.php` (read-only drift check), `core/dbmanager/SchemaCheck.php`, `core/dbmanager/migrations/schema-manifest.json` | `SchemaMigrationOwnerTest`, `SchemaCheckCoreTablesTest`, `EntityMappingTest` (disposable PostgreSQL only) |
| Runtime (`0xFF`) actors, load-order continuity, deferred references (design only) | [RUNTIME-ACTORS.md](RUNTIME-ACTORS.md) | none yet | none yet |
| LLM providers | [CODEX-LOCAL-PROVIDER.md](CODEX-LOCAL-PROVIDER.md) | `drivers/llm/`, `core/dbmanager/Connectors/LLMConnector.php`, `drivers/llm/OpenAiCompatibleDriver.php`, `tools/codex_bridge.py` | `tools/test_codex_*.py` |
| Install, deploy and launchers | [README](../README.md#install), [WINDOWS-LAUNCHER.md](WINDOWS-LAUNCHER.md) | `tools/create-synth-db-wsl.ps1`, `tools/deploy-synth-wsl.ps1`, `start-dev.ps1`, `tools/windows-launcher/` | Launcher tests only: `tools/windows-launcher/Tests/`, `tools/codex-launcher/Test-Startup.ps1`, `tools/test_codex_startup.py`; install and deploy scripts have no automated test |
| Management UI | No dedicated note; [HANDOFF.md](HANDOFF.md#roleplay-page-cleanup) | `ui/`, `ui/api/`, `ui/core/` | `RequestBoundaryTest` |
| Release-tree audit and publication | [server-release-file-audit.md](server-release-file-audit.md), [PUBLIC-SNAPSHOT.md](PUBLIC-SNAPSHOT.md), [THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md) | `tools/audit-release-tree.ps1` | The audit itself |

Cross-cutting status: [FEATURE-PARITY-MATRIX.md](FEATURE-PARITY-MATRIX.md).

## Documentation audit (2026-11-13)

- **Current entry points.** README, CONTRIBUTING, AGENTS, HANDOFF, ALPHA-ACCEPTANCE, PROTOCOL and
  SERVER-FILE-LAYOUT agree on branch policy, loopback topology and evidence boundaries.
- **Feature notes.** Most notes are per-feature records with scope, evidence and open checks.
  The table above supplies source entry points where a note names none.
- **Retired paths.** [NATIVE-DIARY-INSPECTION.md](NATIVE-DIARY-INSPECTION.md),
  [NATIVE-MIDDLETERM-MIGRATION.md](NATIVE-MIDDLETERM-MIGRATION.md),
  [NATIVE-RELATIONSHIP-MIGRATION.md](NATIVE-RELATIONSHIP-MIGRATION.md) and one paragraph of
  [PROTOCOL.md](PROTOCOL.md) describe `ui/api/native*.php` endpoints that are no longer in the
  tree. The [handoff](HANDOFF.md#roleplay-page-cleanup) records their retirement.
  [JEV-ACTIONS.md](JEV-ACTIONS.md) cites `lib/stt_target_jev.php` as a HerikaServer reference,
  not a local file.
- **Gaps.** No dedicated note for native v2 dialogue (`api/v2/`, `managers/`), follower errands
  or the management UI. The class comments in `managers/` and `core/dbmanager/repositories/` are
  currently the best description of the native dialogue owners.
- **Reference guidance** reused or excluded for the conventions:
  [provenance/CURRENT-HERIKA-ALIGNMENT.md](provenance/CURRENT-HERIKA-ALIGNMENT.md#engineering-guidance-references).

## Keeping docs current

Update the feature note, the handoff and the acceptance checklist; do not start a chronological
ledger. Add a row here only when a component gains a note or a new source root. Use relative
links with the exact Git path case (for example `docs/HANDOFF.md`, `docs/provenance/`).
