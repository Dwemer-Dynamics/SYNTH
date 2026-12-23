# ImageGallery

`Synth\Managers\ImageGallery` serves Control Panel > Data & Tools > Image Gallery (`/ui/?section=control&tab=gallery`,
R13d; it replaced `ui/image_gallery.php` and the `ui/cmd/gallery_*` scripts).

- `ImageGallery`: the files of `data/pictures/gallery` (JPEG, PNG, WebP, GIF and MP4), newest first; uploads (JPEG or PNG
  by extension and by content, at most 20 MB, saved under `uploads/` with a new name); delete. Every path is relative to
  the gallery and confined to it with `realpath`.
- `Reimagine`: sends one gallery picture to an image provider and saves the answer as a new gallery picture. `gpt`
  (image edits, key labelled `openai`), `replicate` (key labelled `replicate`) and `openrouter` (a description, then a new
  picture, key labelled `openrouter`). Each runs only when its button is pressed and is billed by the provider. Keys stay
  on the server; provider errors become fixed messages.
- `Animate` (R13e; formerly `ui/cmd/gallery_tool_animate_replicate.php`): a short MP4 (about 7 seconds, 480p) of one
  gallery picture. OpenRouter (key labelled `openrouter`) writes the directions, then Replicate wan-2.2-i2v-fast (key
  labelled `replicate`) makes the video; it is read again only on `https://api.replicate.com/v1/predictions/` and fetched
  only over HTTPS from `*.replicate.delivery`, then stored only if it is an MP4. Runs only on a confirmed press and is billed
  by both providers. The classic `disable_safety_checker` flag is dropped.

Uploads, Reimagine and Animate are refused (409 `gallery_full`), before any provider call, once the gallery has reached
`PIPVISION_GALLERY_MAX_MB` (`managers/VisualContext/GalleryStorage`; 0, the default, is no limit). Deleting always works.

Routes (`api/v1/gallery/files.php`): `GET /api/v1/gallery/files`, `POST /api/v1/gallery/upload` (multipart, field `picture`
and `csrf_token`), `POST /api/v1/gallery/delete`, `POST /api/v1/gallery/reimagine/{gpt|replicate|openrouter}` and (R13e)
`POST /api/v1/gallery/animate`. Every POST takes the edit API write gate (LocalAccess, the management guard with origin
evidence, `X-Synth-Request: edit-api`) and the dashboard session token.
