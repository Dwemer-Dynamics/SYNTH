# SYNTH

SYNTH is an AI companion mod for Fallout 4 and Fallout 4 VR. This repository holds both halves:

| Folder | Holds |
| --- | --- |
| [`client/`](client/) | The F4SE and F4SEVR plugins (`SYNTH.dll`, `SYNTHVR.dll`), their Papyrus scripts, `SYNTH.esp`, `SYNTH.ini` and build files. Start with [client/README.md](client/README.md). |
| [`server/`](server/) | The PHP and PostgreSQL server the plugins talk to, served at `http://<host>/synth/`. Start with [server/README.md](server/README.md). |
| [`protocol/`](protocol/) | The versioned wire contract both halves read: JSON schemas, golden fixtures and their SHA-256 manifests. See [protocol/README.md](protocol/README.md). |

Each folder has its own `AGENTS.md`, coding standards and `.gitignore`. Deployment installs only `server/` (with a copy of `protocol/`) into the WSL server.

Client and server change together: a plugin change that needs a new server route lands in the same pull request.
