# SYNTH Prisma theme packs and Theme Colour

Every SYNTH page in `Data/PrismaUI_F4/views/SYNTH` shares one Fallout 4 look: near-black panels, square 1 px
lines and one hue (Pip-Boy green by default) for text, lines, fills and focus. Red (danger, stop), amber
(warning, offline) and caps gold keep their meaning.

There are two ways to change the colour:

- **Theme Colour** (in game): SYNTH Settings > Dialogue & HUD > HUD > Theme Colour. It also recolours the
  native prompts and the status HUD.
- **Theme pack**: a mod that replaces one file, `theme/override.css`. It can change any token below and add
  its own images. It cannot add controls or settings, and it changes no page logic.

A pack wins over the in-game Theme Colour inside the SYNTH pages. The native prompts and status HUD follow only
the in-game Theme Colour.

## Theme Colour setting

| Choice | Colour (`r, g, b`) | INI value |
| --- | --- | --- |
| Pip-Boy Green (default) | 26, 255, 128 | `0` |
| Amber | 255, 182, 66 | `1` |
| Blue | 64, 196, 255 | `2` |
| White | 240, 240, 240 | `3` |
| Match Game HUD Colour | Fallout 4's own HUD colour | `4` |

- The choice is saved as `[Menu] ThemeColour` in `Data/F4SE/Plugins/SYNTH_custom.ini`. The shipped default
  is in `SYNTH.ini`. A value other than `0` to `4` falls back to Pip-Boy Green.
- **Match Game HUD Colour** reads `[Interface] iHUDColorR`, `iHUDColorG` and `iHUDColorB` from
  `Documents\My Games\Fallout4\Fallout4Prefs.ini` (Fallout 4 VR: `My Games\Fallout4VR`). It reads the
  file again each time a SYNTH page opens, so a HUD colour changed in the game's Display settings shows on
  the next page. A missing file or key gives Pip-Boy Green.
- Flat Fallout 4 only. VR has no SYNTH Prisma pages, and the row is hidden there.

**How it reaches the pages.** Every SYNTH page loads `theme.js`. When a page is ready, the plugin calls
its shared setter, `synthTheme("r,g,b")`. The setter puts `:root { --synth-hue: r, g, b; }` in a style
element just before `theme/override.css`. So the in-game colour wins over `theme/default.css`, and a pack's
`override.css` wins over the in-game colour. A change in SYNTH Settings applies to the open page at once.

**Tinted surfaces.** The default panels are green-tinted near-blacks (for example `--synth-surface`,
`#010603`). For any hue other than the default green, `theme.js` recomputes each tinted token at the same
brightness in the new hue. So one `--synth-hue` recolours every page, from the in-game setting or from a
pack. A pack can still set a tinted token itself; its value wins.

## Files and load order

Each page links, in this order:

1. its own stylesheet(s), for example `menu.css` or `config_manager.css`;
2. `theme/layout.css`: shared sizing tokens (`--synth-scrollbar`, `--synth-scrollbar-thin`);
3. `theme/default.css`: the colour and type tokens below on `:root`, plus token bindings scoped by a page's
   root ID (the Background Life map's `--life-map-*` colours on `#life-map`);
4. `theme/override.css`: shipped with no rules. A theme pack replaces this file;
5. `theme.js`: the shared setter described above.

The page stylesheets keep their own appearance rules and read the tokens, through their short aliases
(`--fo-rgb`, `--fo`, `--text`, `--muted`, `--frame`, `--line`, `--surface`, `--panel-bg` and so on). Set the
`--synth-*` tokens, not the aliases.

`override.css` loads last, so a token it sets on `:root` wins over `default.css`. A rule in it wins when its
selector is at least as specific as the rule it replaces. Start every rule with a root ID so it never reaches
another page.

## Root IDs

| Page | Root IDs |
| --- | --- |
| SYNTH menu, wheel and chat (`index.html`) | `#master-modal` (SYNTH menu), `#npc-wheel` (NPC wheel), `#focus-chatbox-modal` (SYNTH Chat), `#utilities` (Utilities and Custom Location), `#synth-diaries-panel` (Diaries), `#life-panel` (Background Life; its map tab is `#life-map`), `#interact-dialog` (Interact), `#exchange-dialog` (give or trade), `#discard-chat` (discard question), `#profile-dialog` (dimmed layer behind the profile panel `#profile-panel`), `#status` (status line) |
| SYNTH Settings (`config_manager.html`) | `#settings-shell` (the window, all tabs), `#known-dialog` (known NPC details), `#global-review` (review before saving globals), `#mcm-help-tip` (help tip) |
| Plugins (`plugins.html`) | `#plugins-shell` (the Plugins window, list, dynamic settings form, and unsaved-changes dialog) |
| Connection (`startup.html`) | `#startup` |

## Tokens

Set these on `:root` in `override.css`. Every value below is the shipped value, so a pack that leaves a token
unset keeps that part of the default.

| Group | Tokens |
| --- | --- |
| Hue | `--synth-hue` (`26, 255, 128`, an `r, g, b` triple, no `rgb()`) |
| From the hue | `--synth-fo` (full hue), `--synth-text` (.94), `--synth-muted` (.70), `--synth-frame` (.55), `--synth-line` (.26), `--synth-surface-hover` (.16), `--synth-wash` (.12), `--synth-focus`, `--synth-online` (connected server state, .70) |
| Tinted surfaces and inks | `--synth-ink` (text on a filled highlight), `--synth-surface`, `--synth-surface-raised`, `--synth-panel`, `--synth-panel-strong`, `--synth-panel-soft`, `--synth-panel-raised`, `--synth-backdrop` (dimmed game behind the menu), `--synth-wheel-backdrop`, `--synth-dialog-backdrop`, `--synth-dialog-backdrop-soft`, `--synth-portrait`, `--synth-button-top`, `--synth-button-bottom`, `--synth-life-surface`, `--synth-life-text`, `--synth-life-popover`, `--synth-map-frame`, `--synth-map-ground`, `--synth-map-halo` |
| Meaning (never follow the hue) | `--synth-warn` (`#ffc25a`; `#ff7a3d` with an amber hue, see below), `--synth-error` (`#ff8a6a`), `--synth-danger-bright` (`#ff6a4d`), `--synth-danger-border`, `--synth-danger-fill`, `--synth-danger-hover`, `--synth-danger-text`, `--synth-caps` (`#e2c48d`) |
| Shadows | `--synth-shade` (`0, 0, 0`, a triple used with an alpha for drop shadows and dim layers) |
| Type | `--synth-font` (a condensed list ending in `sans-serif`) |
| Sizing (`layout.css`) | `--synth-scrollbar` (8px), `--synth-scrollbar-thin` (6px) |

## Install tree

A pack is loose files installed into `Data`. Its archive holds, from the archive root:

```
PrismaUI_F4/views/SYNTH/theme/override.css
PrismaUI_F4/views/SYNTH/theme/<pack>-<name>.png     (optional, any number)
```

Nothing else in `PrismaUI_F4/views/SYNTH` may be part of a pack. Name every image with a prefix of your own so
it never replaces a SYNTH file or another pack's image. A `url()` in `override.css` is relative to the `theme`
folder. Use local files only: no web addresses and no `data:` URLs.

## One pack at a time

- Every pack provides the same file, `theme/override.css`, and SYNTH ships the empty copy. The copy the game
  reads is the one that wins that file conflict in the mod manager. Make the pack you want win the conflict
  over SYNTH and over any other pack.
- Without a mod manager, copying a pack into `Data` overwrites SYNTH's `override.css`. Keep a copy first.
- To remove a pack, disable it in the mod manager. SYNTH's empty `override.css` wins again and the in-game
  Theme Colour applies again. Without a mod manager, put the shipped file back.
- Restart the game after installing, switching or removing a pack. Whether Prisma reloads a changed
  `override.css` while the game runs is not known yet.

## Example packs

These are documentation snippets, not shipped files. Save one as `theme/override.css`.

**Amber**

```css
/* SYNTH amber pack: the hue alone recolours every page; theme.js tints the surfaces. */
:root {
    --synth-hue: 255, 182, 66;
    /* theme.js already moves warnings to orange-red (#ff7a3d) for an amber hue; set it to choose another. */
    --synth-warn: #ff7a3d;
}
```

**Blue**

```css
/* SYNTH blue pack. */
:root {
    --synth-hue: 64, 196, 255;
}
/* Optional: a page rule scoped by its root ID. */
#master-modal { border-color: var(--synth-fo); }
```

## Appearance rules

A pack may set colours and fills (`color`, `background`, `border-color`, `box-shadow`, `outline-color`,
`accent-color`), faces through `--synth-font`, and `letter-spacing` or `text-transform` on headings. A pack must
not set `display`, `visibility`, `position`, sizes, margins, padding, `font-size`, `overflow`, `z-index`,
`transform`, `opacity`, `pointer-events` or `content`, and must not use `!important`, `@import` or remote
`url()`s. These belong to the pages: changing them can hide, move or cover controls.

## Meaning, focus and contrast

- Keep red for danger and stop, and keep warnings distinct from the hue. Warnings are amber by default, so an
  amber hue moves them to orange-red (`#ff7a3d`). That covers the Amber preset, Match Game HUD Colour when the
  HUD colour is near amber, and a pack's amber `--synth-hue`. The rule: hue 25 to 55 degrees, at least 45%
  saturation, and red as the brightest channel at 128 or more. The native prompts, Control menu and settings
  pages use the same rule. A pack's own `--synth-warn` still wins in the SYNTH pages.
- Keep the focused control readable: SYNTH inverts it (hue fill, `--synth-ink` text). A light hue such as
  White keeps `--synth-ink` dark, so inverted text stays readable.
- Keep panel text at least 4.5:1 against its background.

## Limits

- CSS is not a sandbox. An override is trusted like any other mod file. Install packs only from authors you
  trust, and check every page with the keyboard.
- The server web pages and the F4SE Menu Framework pages are not themed by a pack. The Menu Framework's own
  prompts and status HUD follow the in-game Theme Colour only.
- Checked in a desktop browser against the packaged pages with mock data, not yet in game: custom properties
  in Prisma, the style insertion order and `getComputedStyle` reads in `theme.js`, and the Fallout4Prefs.ini
  read on a real install.
