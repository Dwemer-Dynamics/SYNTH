# Memory workers

- `MiddleTermWorker`: the registered `middleterm` worker. Each unit is one `synth_middleterm_dispatch()` call, run in
  the worker process; after the units it launches `workers/Legacy/task_dispatch.php middleterm-legacy` once for the legacy
  store's half (legacy narratives and `core_memory` compaction).
- `MemoryWorker`: the former name `memory`, now `memory-context` ([`../MemoryContext/`](../MemoryContext/)) under its old
  name, in no lane.
- `MemoryRunner`: one native memory dispatch pass (`workers/Memory/memory_dispatch.php`) and one persisted job
  (`workers/Memory/memory_worker.php <job-id>`). Both service scripts are thin hooks.
- `Native/`: memory job and dispatch (`synth_memory_worker`, `synth_memory_dispatch`), diary jobs
  (`synth_diary_jobs`), middle-term jobs (`synth_middleterm_jobs`), and the legacy middle-term task
  (`middleterm_task.php`, `middleterm_generate.php`, formerly `workers/Legacy/processors/middleterm/`).
  Recall, ranking, diary state and middle-term policy are in `managers/MemoryManager/Native/`.

The other steps of the memory chain have their own folders: `MemoryContext/`, `MemorySources/`, `MemoryEmbedding/`
and `WaitDiary/`.
