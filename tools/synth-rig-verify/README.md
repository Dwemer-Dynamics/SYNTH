# SYNTH PrismaUI & Live Rig Verification Suite

Permanent automated verification harness for SYNTH's PrismaUI views (CHIM 4 1:1 parity, layout/overlap regressions, CSP framing) and live server/audio rig health.

## 1. Automated PrismaUI Verification (Windows or WSL)

Requires Node.js 20+ and an installed Chrome, Edge, or Chromium binary (zero npm packages required — uses native Chrome DevTools Protocol over Node's built-in `WebSocket`).

```powershell
# From the repository root (PowerShell on Windows or LaptopRig)
node tools/synth-rig-verify/verify-prisma-ui.mjs
```

Optional flags:
- `--out-dir <dir>` — write verification PNG screenshots to a custom directory (defaults to a temporary OS directory so the git worktree stays clean).
- `--no-screenshots` — skip PNG capture for fastest CI/local smoke runs.
- `--browser <path>` (or `SYNTH_CHROME_PATH=<path>`) — point to a specific Chrome/Edge/Chromium binary.

What it verifies automatically:
1. **Master Menu**: 12-tile grid, `Player` & `Settings` header buttons, `HUD Layout` corner selectors.
2. **NPC Wheel + 8 Bottom Switches (`#npc-switches`) + Portrait**:
   - Crisp 4×2 grid (`repeat(4, minmax(0, 1fr))`) with zero `[role=switch]::before` leak.
   - Zero bounding-box overlaps between `.npc-wheel-ring`, `.npc-wheel-caption`, `#npc-switches`, and `.npc-wheel-hints` at `1920x1080`, `1280x720`, and `640x360` (720p @ 200% Menu Scale).
   - Base64 `menuPortrait` decodes cleanly (`naturalWidth > 0 && naturalHeight > 0`).
   - Zero `"New Portrait"` / `"Update Portrait"` buttons anywhere in `index.html`.
3. **Interact Dialog (CHIM 4 1:1 parity)**: `Describe What You Do`, 320-item searchable picker, `Amount`, `Compare`/`Give` shown only for transferable items, and zero invented default Quick Actions even when legacy actions are sent.
4. **Chatbox**: Scene & Advanced drawers, Mode/Speech/Mood controls, PipVision toolbar without any portrait button, Recent captions.
5. **Utilities**: All 6 Fallout cards including `Build Map Tiles`.
6. **Create Character**: Form fields + `Generate`, `Save`, and `Spawn` controls.
7. **Background Life + Terrain Map**: Roster + Canvas 2D map rendering (`life_map.js`) + CSP `img-src 'self'`.
8. **Diaries**: Diarist roster + entry rendering.
9. **Settings, Profiles & NPC Editor (`config_manager.html`)**.
10. **Standalone Views**: `plugins.html`, `recent.html`, `status_hud.html`, `confirmation.html`.
11. **In-Game Server Browser (`browser.html`)**: Explicit CSP allowing `frame-src 'self' http://127.0.0.1:* http://localhost:*`, real iframe loads of Player Configuration and Server Home, zero CSP violations, and immunity to harmless `frame-ancestors` warnings.

## 2. Live Server & PocketTTS Rig Verification (WSL / LaptopRig)

Run in WSL or on the Linux server host before any live playtest:

```bash
bash tools/synth-rig-verify/verify-live-rig.sh
```

Environment variables:
- `SYNTH_URL` — SYNTH server base URL (default: `http://127.0.0.1:8110/synth`)
- `AUDIOCPP_URL` — audio.cpp / PocketTTS endpoint (default: `http://127.0.0.1:8086`)
- `SYNTH_SERVER_ROOT` — server install path for `data/voices` permission checks (auto-detects `/var/www/html/SYNTH` and `/var/www/html/synth`)
- `SKIP_PERMS=1` — skip local `data/voices` ownership check when testing remotely
