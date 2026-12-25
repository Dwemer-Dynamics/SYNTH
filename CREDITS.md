# Credits

SYNTH is made by Dwemer Dynamics.

## Authors and contributors

- Reece Meakings (GitHub [RANGROO](https://github.com/RANGROO))
- Augusto Beiro (GitHub [abeiro](https://github.com/abeiro))
- Tyler Maister
- Ploofy AI (GitHub [Ploofyai](https://github.com/Ploofyai))
- samjustin86 (GitHub [samjustin86](https://github.com/samjustin86))

Parts of the code were written with AI coding assistants.

## Upstream baselines

SYNTH builds on earlier open-source work by Dwemer Dynamics, keeping each baseline's original licence and notice:

- **HerikaServer** and **DialecticServer** (MIT, Copyright (c) 2023-2024 Augusto Beiro and others): inherited server
  baseline documented in [server/MIT-LICENSE](server/MIT-LICENSE) and
  [server/THIRD_PARTY_NOTICES.md](server/THIRD_PARTY_NOTICES.md).
- **Dialectic** (MIT, Copyright (c) 2024 Dwemer Dynamics): engine-independent client baseline documented in
  [client/LICENSES/DIALECTIC-MIT.txt](client/LICENSES/DIALECTIC-MIT.txt) and
  [client/THIRD_PARTY_NOTICES.md](client/THIRD_PARTY_NOTICES.md).

## Ecosystem and third-party work

SYNTH uses libraries, SDKs, fonts, icons and community-maintained tooling made by others. Each keeps its own licence.

- **Fallout 4 and Fallout 4 VR** belong to Bethesda Softworks / ZeniMax Media. SYNTH is an independent mod and is not
  endorsed by Bethesda Softworks.
- **F4SE / F4SEVR** (Ian Patterson, Stephen Abel, Paul Connelly and contributors) and **Address Library for F4SE
  Plugins** / **Fallout VR Address Library** (meh321, alandtse and contributors).
- **CommonLibF4** (`libxse/CommonLibF4`) and **CommonLibF4VR** (`ArthurHub/CommonLibF4VR`), **spdlog**, **{fmt}**,
  **rapidcsv**, **rsm-mmio** and **Valve OpenVR**.
- Optional in-game UI hosts: **PrismaUI for Fallout 4**, **F4SE Menu Framework** (`DCCStudios/F4SEMenuFramework`),
  **MCM VR** and **FRIK** (installed separately by the user).
- **PostgreSQL** and **pgvector**, **PHP**, **Apache HTTP Server**, **Doctrine**, **Slim**, **Twig**, **Symfony**,
  **Bootstrap**, **Bootstrap Icons** and **Gloria Hallelujah** by Kimberly Geswein (SIL OFL 1.1).

Full per-component licence tables and notices:

- Game plugins (`SYNTH.dll`, `SYNTHVR.dll` and game files): [client/THIRD_PARTY_NOTICES.md](client/THIRD_PARTY_NOTICES.md)
- Server: [server/THIRD_PARTY_NOTICES.md](server/THIRD_PARTY_NOTICES.md)

Bundled Fallout 4 World Knowledge summaries, character and creature biographies, quest-stage summaries and item
descriptions are adapted in part from [The Fallout Wiki](https://fallout.wiki/) (CC BY-SA 4.0) and Fallout Wiki on
Fandom (CC BY-SA 3.0); derived adaptations remain under CC BY-SA 4.0 with per-entry source URLs and revision links
listed in [server/THIRD_PARTY_NOTICES.md](server/THIRD_PARTY_NOTICES.md) and `server/data/*_attribution.md`.

SYNTH itself is licensed under the GNU General Public License, version 3. See [LICENSE](LICENSE).
