# MemoryManager

Namespace `Synth\Managers\MemoryManager`. One home for the memory, diary and middle-term logic that was spread
over `lib/`. The old `lib/` paths are thin `require_once` hooks over these files, so every entry point, test and
stored row is unchanged.

| Folder | What it holds | Old home |
| --- | --- | --- |
| `Native/synth_memory.php`, `synth_memory_recall.php` | Memory visibility, ordering, source evidence and recall (`core_memory`, `core_memory_log`). | `lib/` |
| `Native/memory_ranking.php`, `memory_helper_vectordb.php` | Ranking and the embedding/vector helper used by recall and `workers/Memory/Native/util_memory_subsystem.php`. | `lib/` |
| `Native/synth_diary_{state,scope,config,browser,status}.php` | Diary state, scope, settings, browser and request status. | `lib/` |
| `Native/synth_middleterm.php`, `_approval`, `_scope`, `_regeneration` | Middle-term narrative read model, approval and regeneration policy. | `lib/` |

| `MiniMe/MiniMeClient.php` | The MiniMe `/embed` call (384 dimensions) used by the `memory-embedding` worker, outside any request. | new |
| `MemoryEditor.php`, `MemoryEditRefused.php` | Forget, restore, edit and undo memories (`core_memory`, and forget/restore of `core_memory_summary`), each change compared by `revision` and recorded in `core_memory_edit_audit`. | new |
| `MemorySync.php` | Sync now (wakes the memory workers), legacy digest rebuild, and review/approval of a native narrative's regeneration plan. | new |

The worker side is split as chevo splits it, one registered worker per step (see [`workers/README.md`](../../workers/README.md)):
`wait-diary` writes queued diaries, `memory-context` writes summaries, `memory-sources` copies published diaries into
`core_memory` (`source_type='diary'`, marked `Native-diary,<id>` in `tags`; Background Life diary entries likewise as
`Bgl-diary,<id>`, see `managers/BglManager/README.md`), `memory-embedding` adds MiniMe vectors to
summaries and diaries published without one, and `middleterm` writes the per-NPC digests. The memory and diary jobs no
longer call MiniMe themselves. The job, dispatch and diary functions stay in [`workers/Memory/Native/`](../../workers/Memory/Native/)
and keep their `core_worker_job` leases, fencing tokens and save-visibility checks; the worker classes only bound and count.
chevo's `memory-individual` worker is not ported yet: it needs an owner column on the memory store.

Forgetting is soft. A forgotten row keeps its place: a forgotten native summary stays in its batch chain, so the batches
after it remain valid, but recall and new middle-term digests leave it out. Legacy recall (`MemoryDao`) skips forgotten
rows too. The admin surface is `POST /api/v1/edit/memory-edits` (loopback, same-origin and an `X-Synth-Request` header)
and the Memories page (`/ui/?section=roleplay&tab=memory`), where Forget and Restore replace Delete.

## TurnPostRequest

`TurnPostRequest::run()` runs after a legacy turn's reply was sent, formerly `processor/postrequest.php`: the MiniMe
topic of what was said, the post-reply memory search, and the scene classifier's genre for the speaker. Output it prints
is discarded when the reply was already emitted. Moved unchanged (R07b).

## DiaryBook

The Roleplay page's diary books (P37c): who has diary entries, and one NPC's entries oldest first with Fallout dates
(`ContextManager\AdventureJournal::dateTimeOf()`). Read-only; a name must match one of an entry's people exactly. Route:
`roleplay/diaries[?npc=]` (`api/v1/README.md`).
