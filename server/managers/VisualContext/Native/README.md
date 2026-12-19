# managers/VisualContext/Native

Visual context request validation and owned result commit, moved from lib/.

Files: `visual_context.php` `visual_context_request.php` 

The matching `lib/` paths are thin `require_once` hooks over these files, so entry points, tools and tests are unchanged. The functions are still global; they move into namespaced classes in later steps.

`action_describe` (v2, flat only) is a describe capture for Use PipVision: it requires `subject` and `action_id`, needs
`action.use_pipvision` beside `visual_context.describe`, and is stored and bound like `describe`. `CaptureProcessor`
claims the named action once before the provider call (`ActionsManager\UsePipVision`).
