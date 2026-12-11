# SYNTH repository instructions

- One repository: the F4SE/F4SEVR client in `client/`, the PHP/PostgreSQL server and web UI in
  `server/`, and the shared wire contract in `protocol/`. Read `client/AGENTS.md` or
  `server/AGENTS.md` for the folder you change. A change that needs both halves is one PR.
- Start every feature branch from origin/unstable. Open every topic PR as a draft targeting
  unstable. Promotions are only same-repository unstable -> dev and dev -> synth; never open a
  PR from alpha or a reverse/skipped promotion. See client/BRANCHES.md and the CONTRIBUTING.md files.
- Preserve runtime adapters, game-thread ownership and save compatibility. Keep plugin/server
  contracts structured as JSON with explicit schema names.
- Database changes must be represented in the baseline or migration chain as appropriate and
  remain safe for existing installs.
- Do not commit credentials, game files, generated binaries, logs, local configuration, caches,
  generated speech, database dumps or vendored test dependencies.
- Hosted CI builds and tests source; release packaging stays local. Run
  `server/tools/audit-release-tree.ps1` before publishing server changes.
- Report actual checks and distinguish builds from flat and VR gameplay evidence.
