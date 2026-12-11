# WorldKnowledgeManager (namespace home)

The `Synth\Managers\WorldKnowledgeManager\WorldKnowledgeManager` class is `WorldKnowledgeManager.php` here. This folder also holds the World Knowledge and Fallout content logic that lived in `lib/`; the old `lib/` paths are thin `require_once` hooks over these files, so entry points, tools and tests are unchanged.

`WorldKnowledgeLibrary.php` holds the writes of the World Knowledge library page (`/ui/configuration?tab=worldknowledge`, served by `api/v1/editing/worldknowledge-library.php`): save, Edit copy of a stock article, recoverable remove (the article is marked inactive, not erased) and recover. It applies the legacy page's topic, alias and access-rule rules and refreshes the search vector.

`TurnWorldKnowledge.php` is World Knowledge for a legacy dialogue turn, formerly the gate in `main_synth_pipeline.php`
and `processor/worldknowledge.php` (R14a): when `WORLDKNOWLEDGE_INFINIUM` is on, the grounded articles for the
player's input, with the stored current topic, the previous exchange and the extractor fallback, then the forced
location and actor context, rendered into `WORLDKNOWLEDGE_HINT` and audited. `settingEnabled()` and `enabled()` replace
the global `isWorldKnowledgeSettingEnabled()` and `isWorldKnowledgeEnabled()`. Moved unchanged; no plain globals.

| Folder | What it holds | Old home |
| --- | --- | --- |
| `Native/worldknowledge_catalog.php`, `_topic.php`, `_vocabulary.php` | The shipped factory catalogue and its validation, topic identifiers, everyday vocabulary. | `lib/` |
| `Native/worldknowledge_runtime.php`, `_retrieval.php`, `_forced_context.php`, `_llm_service.php` | Effective settings, deterministic retrieval, forced context and the LLM topic extractor. | `lib/` |
| `Fallout/fallout_content_pack.php`, `_catalog.php`, `_stats.php` | The Fallout content pack installers. | `lib/` |
