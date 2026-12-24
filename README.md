# SYNTH

SYNTH is an AI companion mod for Fallout 4 and Fallout 4 VR. This repository holds both halves:

| Folder | Holds |
| --- | --- |
| [`client/`](client/) | The F4SE and F4SEVR plugins (`SYNTH.dll`, `SYNTHVR.dll`), their Papyrus scripts, `SYNTH.esp`, first-start `SYNTH.ini` defaults, PrismaUI views, and build files. Start with [client/README.md](client/README.md). |
| [`server/`](server/) | The PHP and PostgreSQL 17 server the plugins talk to, served at `http://<host>:8087/synth/`. Start with [server/README.md](server/README.md). |
| [`protocol/`](protocol/) | The versioned wire contract both halves read: JSON schemas, golden fixtures and their SHA-256 manifests. See [protocol/README.md](protocol/README.md). |

Each folder has its own `AGENTS.md`, coding standards and `.gitignore`. Deployment installs only `server/` (with a copy of `protocol/`) into the WSL or Linux server.

Client and server change together: a plugin change that needs a new server route lands in the same pull request.

## Install and release docs

- **Release notes (SYNTH 1.0.0):** [BETA.md](BETA.md)
- **Server installation (Apache, PHP 8.4, PostgreSQL 17, workers):** [server/install.txt](server/install.txt)
- **Server releases and upgrades:** [server/SERVER-RELEASES.md](server/SERVER-RELEASES.md)
- **Fallout 4 (Flat) package guide:** [client/packaging/README-flat.txt](client/packaging/README-flat.txt)
- **Fallout 4 VR package guide:** [client/packaging/README-vr.txt](client/packaging/README-vr.txt)

## Licence and credits

SYNTH, both `client/` and `server/`, is licensed under the GNU General Public License, version 3. See [LICENSE](LICENSE).
Authors and upstream credits are listed in [CREDITS.md](CREDITS.md). Third-party notices are listed in
[client/THIRD_PARTY_NOTICES.md](client/THIRD_PARTY_NOTICES.md) and [server/THIRD_PARTY_NOTICES.md](server/THIRD_PARTY_NOTICES.md).
