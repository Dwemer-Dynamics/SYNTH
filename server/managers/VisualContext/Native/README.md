# managers/VisualContext/Native

Visual context request validation and owned result commit, moved from lib/.

Files: `visual_context.php` `visual_context_request.php` 

The matching `lib/` paths are thin `require_once` hooks over these files, so entry points, tools and tests are unchanged. The functions are still global; they move into namespaced classes in later steps.

`action_describe` (v2, flat only) is a describe capture for Use PipVision: it requires `subject` and `action_id`, needs
`action.use_pipvision` beside `visual_context.describe`, and is stored and bound like `describe`. `CaptureProcessor`
claims the named action once before the provider call (`ActionsManager\UsePipVision`).

`place_describe` (v2, flat only) is a background place look: it has no `subject` and needs
`vision.place_background.v1` beside `visual_context.describe`. `CaptureProcessor` refuses it with
`place_vision_disabled` while `VISION_BACKGROUND_PLACES` is off, answers `ok` with `code` `place_known`,
`place_unnamed` or `place_limit` before storing anything when the place already has a look (authored, locked, or
described within `VISION_PLACE_REFRESH_HOURS`; 0, the default, means ever), has no location, or
`VISION_PLACES_PER_HOUR` or `VISION_PLACES_PER_SESSION` (0, the default, is no limit) is reached (then dropping the frame the game just uploaded while nothing refers to it), and otherwise describes
the place alone (no people, no reaction) and keeps the text with `VisionLooks::recordPlace`.
It is stored as `describe` in `core_visual_context`; its request keeps the real mode.
The init status that grants `place_vision` also lists `place_vision_known` (`VisionLooks::knownPlaceKeys`): the
lowercase `worldspace|location` keys of places that count as `place_known`, newest first, at most 512 of at most 300
bytes each. The game skips those places, so it captures only new ones; a failed read sends no list.
