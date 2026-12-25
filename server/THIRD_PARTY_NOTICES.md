# Third-party notices: SYNTH server

This file lists third-party code, PHP packages, fonts, web UI assets and bundled data used by the SYNTH server in
`server/` and how each one is handled. The game plugins have their own list in
[client/THIRD_PARTY_NOTICES.md](../client/THIRD_PARTY_NOTICES.md).

**Project licence:** SYNTH's own code is licensed under the GNU General Public License, version 3 (root
[LICENSE](../LICENSE) and `server/LICENSE`). Third-party components retain their original licences and notices.
`server/MIT-LICENSE` is the unmodified inherited HerikaServer / DialecticServer MIT notice and names no SYNTH
copyright holder. The inherited server code stays under `MIT-LICENSE`; GPL-3.0 does not narrow those MIT terms. Do not
remove or alter `server/MIT-LICENSE`. See [docs/HANDOFF.md](docs/HANDOFF.md#licensing-and-publication).

## Inherited code

| Component | Licence | Notes |
| --- | --- | --- |
| [HerikaServer](https://github.com/Dwemer-Dynamics/HerikaServer) via [DialecticServer](https://github.com/Dwemer-Dynamics/DialecticServer) (`cc2205e`, see `docs/provenance/DIALECTICSERVER-BASELINE.md`) | MIT, "Copyright (c) 2023-2024 Augusto Beiro and others" | Full text in `server/MIT-LICENSE`. Keep it with every copy or substantial portion. |

## PHP packages (Composer)

Composer installs these 37 production packages from `composer.lock` into `vendor/` at deploy time (`vendor/` is not
tracked in Git). Each package ships its own licence file in `vendor/`. Review this table whenever `composer.lock`
changes.

| Package | Version | Licence | Source |
| --- | --- | --- | --- |
| doctrine/collections | 2.6.0 | MIT | https://github.com/doctrine/collections |
| doctrine/dbal | 4.5.1 | MIT | https://github.com/doctrine/dbal |
| doctrine/deprecations | 1.2.0 | MIT | https://github.com/doctrine/deprecations |
| doctrine/event-manager | 2.1.1 | MIT | https://github.com/doctrine/event-manager |
| doctrine/inflector | 2.1.1 | MIT | https://github.com/doctrine/inflector |
| doctrine/instantiator | 2.0.0 | MIT | https://github.com/doctrine/instantiator |
| doctrine/lexer | 3.0.3 | MIT | https://github.com/doctrine/lexer |
| doctrine/migrations | 3.9.8 | MIT | https://github.com/doctrine/migrations |
| doctrine/orm | 3.8.0 | MIT | https://github.com/doctrine/orm |
| doctrine/persistence | 4.2.1 | MIT | https://github.com/doctrine/persistence |
| fig/http-message-util | 1.1.5 | MIT | https://github.com/php-fig/http-message-util |
| nikic/fast-route | 1.4.0 | BSD-3-Clause | https://github.com/nikic/FastRoute |
| psr/cache | 3.0.0 | MIT | https://github.com/php-fig/cache |
| psr/container | 2.0.2 | MIT | https://github.com/php-fig/container |
| psr/http-factory | 1.1.0 | MIT | https://github.com/php-fig/http-factory |
| psr/http-message | 2.0 | MIT | https://github.com/php-fig/http-message |
| psr/http-server-handler | 1.0.2 | MIT | https://github.com/php-fig/http-server-handler |
| psr/http-server-middleware | 1.0.2 | MIT | https://github.com/php-fig/http-server-middleware |
| psr/log | 3.0.2 | MIT | https://github.com/php-fig/log |
| ralouphie/getallheaders | 3.0.3 | MIT | https://github.com/ralouphie/getallheaders |
| slim/psr7 | 1.9.0 | MIT | https://github.com/slimphp/Slim-Psr7 |
| slim/slim | 4.16.3 | MIT | https://github.com/slimphp/Slim |
| slim/twig-view | 3.4.1 | MIT | https://github.com/slimphp/Twig-View |
| symfony/console | v7.4.23 | MIT | https://github.com/symfony/console |
| symfony/deprecation-contracts | v3.8.1 | MIT | https://github.com/symfony/deprecation-contracts |
| symfony/polyfill-ctype | v1.37.0 | MIT | https://github.com/symfony/polyfill-ctype |
| symfony/polyfill-intl-grapheme | v1.43.3 | MIT | https://github.com/symfony/polyfill-intl-grapheme |
| symfony/polyfill-intl-normalizer | v1.43.0 | MIT | https://github.com/symfony/polyfill-intl-normalizer |
| symfony/polyfill-mbstring | v1.44.1 | MIT | https://github.com/symfony/polyfill-mbstring |
| symfony/polyfill-php81 | v1.38.1 | MIT | https://github.com/symfony/polyfill-php81 |
| symfony/polyfill-php84 | v1.43.0 | MIT | https://github.com/symfony/polyfill-php84 |
| symfony/polyfill-php86 | v1.43.0 | MIT | https://github.com/symfony/polyfill-php86 |
| symfony/service-contracts | v3.8.1 | MIT | https://github.com/symfony/service-contracts |
| symfony/stopwatch | v7.4.8 | MIT | https://github.com/symfony/stopwatch |
| symfony/string | v7.4.22 | MIT | https://github.com/symfony/string |
| symfony/var-exporter | v7.4.22 | MIT | https://github.com/symfony/var-exporter |
| twig/twig | v3.32.1 | BSD-3-Clause | https://github.com/twigphp/Twig |

The 27 development packages in `composer.lock` (PHPUnit 11 and its dependencies) are for tests only and are not
shipped.

## Bundled web UI assets and fonts

| Path | Component | Author / Origin | Licence |
| --- | --- | --- | --- |
| `ui/lib/ui/bootstrap/bootstrap.min.css`, `ui/lib/ui/bootstrap/bootstrap.bundle.min.js` | Bootstrap 5.3.1 | The Bootstrap Authors (https://getbootstrap.com/) | MIT (header notice kept in each file) |
| `ui/assets/vendor/bootstrap-icons/bootstrap-icons.min.css`, `ui/assets/vendor/bootstrap-icons/fonts/bootstrap-icons.woff2` | Bootstrap Icons 1.10.5 (self-hosted, see `ui/assets/vendor/bootstrap-icons/PROVENANCE.md`) | The Bootstrap Authors | MIT (`ui/assets/vendor/bootstrap-icons/LICENSE`) |
| `data/fonts/GloriaHallelujah-Regular.ttf` | Gloria Hallelujah | Copyright (c) 2010 Kimberly Geswein (https://github.com/google/fonts/tree/main/ofl/gloriahallelujah) | SIL Open Font License 1.1 (`data/fonts/OFL.txt`) |
| `ui/images/paper.jpg` | Diary paper texture | Inherited from HerikaServer / DialecticServer | MIT (`server/MIT-LICENSE`) |
| `ui/assets/lib/` | SYNTH shared dashboard scripts | SYNTH | Project licence (GPL-3.0) |

No other font binaries are shipped in `server/data/fonts/` or `server/ui/`.

Service and model provider logos under `ui/images/core/icons/` are the trademarks of their respective owners and are
used solely to identify each service.

## Loaded from CDNs at runtime (not redistributed)

The legacy stylesheet imports below make browser requests to Google Fonts when those styles load. Those requests leave
the local machine; no font files from Google Fonts are bundled in the repository.

| Resource | Where referenced | Licence |
| --- | --- | --- |
| Google Fonts: Caveat, Fasthand, Germania One, Spline Sans Mono | `ui/css/main.css`, `ui/css/style.css` | SIL Open Font License 1.1 |

## Bundled data

| Path | Component | Licence |
| --- | --- | --- |
| `data/fallout_worldknowledge_*` (catalog, vocabulary, sources) | Summaries derived from [The Fallout Wiki](https://fallout.wiki/) | CC BY-SA 4.0. See `data/fallout_worldknowledge_attribution.md` and the source URLs in `data/fallout_worldknowledge_sources.jsonl`. Derived summaries stay under the same licence (share-alike). |
| `data/fallout4_content_*`, `data/fallout4_named_bios.csv`, `data/fallout4_common_descriptions.csv`, `data/fallout4_character_completion_review.json`, `data/fallout4_catalogue_seed.sql` | Authored character, equipment and object adaptations and generated catalogue SQL | Adapted content stays under CC BY-SA 4.0 (Fandom originals CC BY-SA 3.0); see `data/fallout4_content_attribution.md` and per-row source URLs in `data/fallout4_content_sources.json`. Generated SQL retains the underlying content attribution. No game assets are included. |
| `data/fallout4_creature_bio_templates.sql`, `data/fallout4_creatures*.json`, `data/fallout4_creatures_sources.jsonl` | Original SYNTH creature prose written from credited Fallout Wiki pages; FormIDs cross-checked against public references | Adaptations CC BY-SA 4.0; Fandom originals CC BY-SA 3.0. See `data/fallout4_creature_bio_templates_attribution.md` and per-template revision IDs. |
| `data/fallout4_cast.json`, `data/fallout4_cast_sources.jsonl`, `data/fallout4_appearance_sources.jsonl` | Named character biographies adapted from credited Fallout Wiki contributors | Adaptations CC BY-SA 4.0; Fandom originals CC BY-SA 3.0. See `data/fallout4_cast_attribution.md` and per-row source URLs and revision IDs. |
| `data/catalog-packs/*.json` | Packaged Fallout 4 cast, character, creature, item and World Knowledge catalog packs | Derived from the attributed datasets above; retains the same CC BY-SA 4.0 / CC BY-SA 3.0 attribution. |
| `resources/factions/fallout4-curated.json`, `resources/bgl-maps/*.json`, `resources/gestures/*.csv`, `resources/llm-templates/*.php` | Curated Fallout 4 faction metadata, map tables, animation ID lists (no game animations shipped) and prompt templates | Project licence (GPL-3.0) and inherited `MIT-LICENSE` where applicable. |

## Project icon

`ui/images/synth.png` is the SYNTH product icon (1254x1254 RGBA PNG, SHA-256
`15cf55947a5cb9aad71727277910ae208ee95210982a466a1396de4aaf05f1b2`). The project's human
maintainer supplied it on 2026-10-06 as the authoritative icon, and it is copied byte-for-byte.
It is not a third-party component, and no separate licence or author is recorded for it here.
`ui/images/favicon.ico` (16 to 256 px) is a mechanical Pillow resize of that PNG, with no
other edits. `ui/images/synth-navbar.png` (128x128 RGBA PNG, SHA-256
`49fac61762e5b4544475e5fb6f5b61477b636b78a63e42b01b2bd42ab5e9784a`) is a mechanical derivative
of the same source PNG: Pillow 12.3.0 `resize((128, 128), LANCZOS)`, saved with `optimize=True`,
alpha kept, no other edits. The navbar shows it at 50x50; the favicon link uses `favicon.ico`.
The full-size `synth.png` stays the unchanged source and is not loaded by the UI.

## Navbar banner

`ui/images/synth-navbar-banner.png` (2185x152 RGBA PNG, SHA-256
`5684be8693cf676f2bd9f998dbe4cf2a3e9f6b747eeb62d9f41489ea9052ba09`) is the unchanged original
panorama supplied by the project's human maintainer on 2026-10-06. No author, source or licence
is recorded for the supplied original here.

`ui/assets/navbar-panorama.jpg` (9290x128 JPEG) is the navbar background since 2026-12-22. It
joins ten original AI-generated oil paintings of Fallout 4 places, made at the maintainer's request
from in-game screenshots and concept art on the Fallout Wiki (fallout.fandom.com). The scenes and
every reference picture are listed in `ui/assets/navbar-panorama.md`. It replaced the earlier
`ui/images/synth-navbar-banner-seamless.png`, an AI-generated seamless derivative of the banner above.

## Removed for missing provenance

On 2026-10-06 these files were removed from the tracked tree because they had no recorded source,
consent or redistribution right: `data/voices/TheNarrator.wav`, `debug/data/test.wav`,
`ui/css/font/Gothic821CondensedRegular.otf` and `ui/css/font/MonofontoRg.otf`. Local copies are
Git-ignored, and `tools/audit-release-tree.ps1` rejects their return. The UI theme maps those
font family names to fonts already installed on the viewer's system.

These inherited images were removed for the same reason: `ui/images/npc/vaultboy.png`,
`vaultgirl.png` and `roboicon.webp`, the inherited book icon `ui/images/worldknowledge_infinium.png`,
the game-scene navbar strip `ui/images/navbarback.png`, and the unused wordmarks
`ui/images/serverlogo.png` and `serverlogodev.png`. Original SVG primitives
(`ui/images/npc/portrait-*.svg`, `ui/images/worldknowledge.svg`) replace the active ones, and the
navbar uses the panorama described above. The release audit rejects the old files and any UI
reference to them.

The unused `ui/images/DwemerDynamics.png` was also removed in the inspector-backend cleanup;
no runtime UI references remained. Its removal does not establish rights to other assets.

## Not yet reviewed

Any remaining inherited legacy image asset from the initial import (`4177408`) without explicit
provenance above is tracked in
[docs/ALPHA-ACCEPTANCE.md](docs/ALPHA-ACCEPTANCE.md#publication-gates).

Fallout and related names, places and lore belong to Bethesda Softworks / ZeniMax Media.
The SYNTH server is not endorsed by Bethesda Softworks.
