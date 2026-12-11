# `ui/assets/lib`: the shared page library (`window.SynthUi`)

Small, dependency-free classic scripts that every Slim/Twig page of the SYNTH dashboard shares: HTML escaping, a DOM
builder, JSON requests, URL builders, the unsaved-changes guard, status lines and toasts, and the page bootstrap. They
mirror chevo's `ChimUi` (abeiro/chevo `ui/assets/lib`) call for call, so a page ported from chevo changes `ChimUi` to
`SynthUi` and little else.

`layouts/shell.twig` loads the files in this order, after `top-nav.js` and before each page's `{% block scripts %}`:

```
lib/dom.js  lib/url.js  lib/api.js  lib/guard.js  lib/toast.js  lib/page.js
```

They are served by the confined `/ui/assets/{path}` route in `ui/public/index.php` (`/ui/assets/lib/dom.js`).

## API

| Call | What it does |
| --- | --- |
| `SynthUi.escape(value)` | `null`/`undefined` become `''`; `& < > " '` become `&amp; &lt; &gt; &quot; &#39;`. Use it for every value placed in `innerHTML`. |
| `SynthUi.h(tag, attrs, ...children)` | Builds an element. `class` sets `className`, `text` sets `textContent`, `true` writes an empty attribute, and `false`/`null`/`undefined` (or an empty `title`) are skipped. Children are flattened; non-nodes become text. Also `SynthUi.dom.el`, `SynthUi.dom.qs` and `SynthUi.dom.qsa`. |
| `SynthUi.url.for(root)` | Returns `{ui(path, params), edit(path), root(path)}`, built from the root's `data-ui-base`, `data-api-base` (`/api/v1/edit`) and `data-api-root` (`/api/v1`). `ui` leaves out empty parameters. |
| `SynthUi.api.send(url, opts)` | `fetch` with `cache: 'no-store'` and `Accept: application/json`. A `body` is sent as JSON with `Content-Type: application/json`; a `purpose` adds `X-Synth-Request: <purpose>`. Resolves `{ok, status, data, readable, response}`. A lost connection throws `{message: 'The server could not be reached.', status: 0, code: '', unknown: true, cause}`; an `AbortError` passes through unchanged. |
| `SynthUi.api.json(url, opts)` | Like `send`, but resolves only a successful JSON object. Otherwise it throws `{message, status, code, unknown}`: `message` is the body's `error`, `code` its `code` (`synth.error.response.v1`), and `unknown` means a write may have completed (no readable error, or status 500 or above). |
| `SynthUi.api.EDIT` | `'edit-api'`: the purpose every write to `/api/v1/edit` and `/api/v1/editing/*` must carry (`{purpose: SynthUi.api.EDIT}`). |
| `SynthUi.guard(isBlocked)` | Registers a check for the one shared `beforeunload` listener and returns a function that removes it. |
| `SynthUi.status(node, text, kind)` | Writes a status line; `kind: 'error'` sets `role="alert"`, anything else `role="status"`; the kind is also `data-kind` for `app.css`. |
| `SynthUi.toast(text, {scope, duration, kind})` | Fills `#toast .message` (the `ui.toast()` macro), adds `show`, and hides it after `duration` ms (default 5000). |
| `SynthUi.page(key, init, options)` | The page bootstrap (below). |

## Page modules

A page script is one call:

```js
SynthUi.page('system-health', ctx => {
    'use strict';
    // ctx: {key, root, data, signal, url, api, guard, status, toast, h, escape}
    // page code only: no local escape, fetch wrapper, URL builder or beforeunload listener.
    return () => { /* dispose: stop timers, abort requests, mark the page disposed */ };
});
```

- The root is `options.root` (a selector) or `[data-page="<key>"]`; `layouts/page.twig` writes `data-page` from the
  page's `key`. With no root, nothing runs.
- On a real page exit (`pagehide` that is not a back/forward-cache entry), `ctx.signal` is aborted and the returned
  dispose function is called. Pass `ctx.signal` to every request.
- chevo's `legacyRedirect` option is not here: SYNTH's old URLs are `.php` pages, which the server redirects
  (`$legacyRedirect` in `ui/public/index.php`).

Rules:
- Add no new `window.*` names; shared helpers belong here, under `SynthUi`.
- Don't read another script's globals while the file is being parsed. Read them inside `init`.
- Keep each page's own wording for errors. `SynthUi.api.send` lets a page map statuses to its own messages.

## `SynthUi.library` (library pages only)

`lib/library.js` is not in the shell's list: `layouts/library.twig` loads it for the library pages (NPC Biographies,
Descriptions, World Knowledge). `SynthUi.library.mount(ctx, config)` fills that layout's filters, table, pager and edit
dialog from the page's rows, columns and actions, and returns `{reload, edit, write, offerUndo, listAll, dispose}`; the
file's header comment is the reference. It is the SYNTH form of chevo's `library-source.js` and `library-list.js`.

Pages on this library so far: `system-health.js`, `connectors.js` (the LLM, TTS, STT and ITT workbench), `keys.js`
(API Keys), and the read-only Control Panel views `request-logs.js`, `response-queue.js`, `cost-breakdown.js`,
`cache.js`, `relationship-logs.js`, `worldknowledge-audit.js` and `server-logs.js`, then Home (`home.js`) and Player (`player.js`), and the
library pages `biographies.js`, `descriptions.js` and `worldknowledge.js`, `locations.js` (Locations), the Action Catalog
`action-catalog.js`, `npcs.js` (SYNTH NPCs), and `settings.js`, `profiles.js` and `prompts.js` (Global Settings, Profiles,
Prompts Manager).
