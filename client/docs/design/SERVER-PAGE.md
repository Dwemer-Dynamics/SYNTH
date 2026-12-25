# In-game server page

Flat SYNTH shows some of the configured server's own dashboard pages inside the game, as CHIM 4's
server browser does (`client/docs/design/service-browser.md` in CHIM 4). The shell is
`Data/PrismaUI/views/SYNTH/browser.html`, `browser.css` and `browser.js`; the native owner is
`src/fallout/flat/flat_server_page.cpp`. VR, and flat without PrismaUI, keep the system browser.

## Pages and callers

`PluginSession::dashboard_url` and `placed_editor_url` build every address from the validated
`[Server] BaseUrl`. No address comes from a page, an NPC or the server.

| Caller | Page |
| --- | --- |
| Menu Server Home; SYNTH Control Open Server Dashboard | `ui/` |
| Menu header Player, Narrators | `ui/configuration?tab=player#player-character`, `?tab=narration` |
| Diaries Narrator Diary | `ui/?section=roleplay&tab=diaries#narrator` (or `#narrator/<playthrough>/<session>`) |
| Plugins window Open `<page title>` | `ui/plugin/<id>/web/<path>?synth_embed=1` (or `ui/extensions/<id>/web/<path>?synth_embed=1`) |
| Background Life Open On Server (roster, History) | `ui/?section=roleplay&tab=backgroundlife`, `&bgl_tab=history` |
| Settings Open On Web; SYNTH Control Configure NPC | Models, Profiles (optionally one profile), Narrators, Prompts, Settings, NPCs, one placed NPC's editor |

The Flat SYNTH menu's Plugins button opens the native in-game Plugins window (`plugins.html`,
`flat_plugins_view.cpp`) instead of framing `ui/configuration?tab=serverplugins`. VR and Flat without
PrismaUI keep `DashboardPage::plugins` opening `ui/configuration?tab=serverplugins` in the desktop web
browser.

Server Home opens in the in-game browser on Flat when PrismaUI is active, falling back to the desktop
web browser when PrismaUI is absent, disabled, or cannot show it. SYNTH Control (the native menu) also
tries the in-game browser on Flat for Open Server Dashboard and Configure NPC, closing SYNTH Control
first and falling back to the desktop web browser when PrismaUI is unavailable. VR keeps the desktop
web browser.

`flat_server_page.cpp` and `browser.js` (`window.synthBrowserVersion = 2`) both check the address against
the same fixed list: an `http` or `https` base with no user name, encoded or dot path segments, then one of
the pages above or an allowlisted plugin web page (`plugin/<id>/web/...?synth_embed=1`). Anything else is
refused. A refused address, a failed or outdated shell or a missing PrismaUI opens the page in the web
browser instead.

## Opening and closing

The caller closes its own window first. The page then waits, for up to 2 seconds, until no PrismaUI
view holds focus, and drops the open when the game changes, a game menu opens or the game loses the
foreground. It then shows the shell, takes focus and sends `synthBrowserSetState` with the opening
number and address.

Close always asks first (Keep Open is focused). Only Close Page sends
`{"action":"close","opening":"<n>"}` through `synthBrowserCommand`, and only the current opening's
command closes the page. Escape opens or cancels the question; Escape inside the server page cannot
reach the shell, so the Close button stays. A load, a game menu, lost focus or the game losing the
foreground closes the page and discards its drafts. Saves already submitted are not rolled back.

The frame sandbox allows scripts, same-origin server calls, forms and dialogs; popups, top-level
navigation and downloads are off. Unlike CHIM 4, the frame stays on the server's own origin: a link to
another site does not load in it. Use a normal browser for those links and for file exports.
The shell scales the page to 80% in an 80% window (unscaled below 900 pixels wide), as CHIM 4 does.

## Server side

The frame's first load is a cross-site iframe navigation from the game's local page, which the
dashboard's same-origin guard refused. `synthManagementInGameFrame` (`server/lib/management_request_guard.php`)
lets a GET or HEAD with `Sec-Fetch-Site: cross-site`, `Sec-Fetch-Mode: navigate`,
`Sec-Fetch-Dest: iframe` and no `Origin` through, and that response carries
`Content-Security-Policy: frame-ancestors 'self' file:`, so a browser shows the page only inside the
server's own pages or a local file page, never inside another web site. Requests made by the framed
page are same-origin and unchanged.

## Not verified

Loading, typing, scrolling, session cookies inside the frame, the sandbox, focus release and the
`file:` frame-ancestors match need flat in-game checks. Mock renders cannot show them.
