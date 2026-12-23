# VisualContext

`Synth\Managers\VisualContext` holds what PipVision sees: captures from the game, their descriptions and the kept looks.

- `CaptureProcessor`: one capture from the game (`POST /itt.php`, `/api/v1/vision/describe`), claimed once, then stored,
  cut to an NPC portrait or described.
- `VisionLooks`: the kept looks of places and NPCs, and the limits of background place descriptions.
- `PipVisionGallery`: the captures on the PipVision page and what its buttons do.
- `GalleryStorage`: which pictures stay on disk.
  - `PIPVISION_KEEP_PICTURES` (on): off releases each new capture's picture once it was described. The capture row, its
    description and the NPC portrait cut from it stay. Uploads and tool results are not affected.
  - `PIPVISION_GALLERY_MAX_MB` (0 = no limit): disk space of captures and `data/pictures/gallery` together. When it is
    used up, captures are still described but their pictures are not kept, and uploads, Reimagine and Animate are refused
    before any provider call. Pictures already kept are never deleted. CHIM's default is 2048; SYNTH had no limit before.
  - Deleting a capture also deletes its picture when nothing else uses it.
- `PortraitAppearance`: writes an NPC's empty `appearance` from the portrait the game just stored, after the game has its
  answer.
  - `PORTRAIT_APPEARANCE_MODE`: `off` (default), `created` (characters made with Create Character) or `all`. CHIM's
    default is `all`; SYNTH keeps vision calls off until asked.
  - `PORTRAIT_APPEARANCE_PER_HOUR` (20, 1-120): calls in any 3600 seconds, failed ones included.
  - Locked and object NPCs and any NPC with an appearance are skipped, and checked again under the row lock before the
    write. The write is kept in the NPC's profile history as a `server` change.
