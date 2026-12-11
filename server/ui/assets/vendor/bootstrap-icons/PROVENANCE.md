# Bootstrap Icons 1.10.5 (self-hosted)

- Source: the npm package `bootstrap-icons@1.10.5` (the version the classic page head loaded from cdn.jsdelivr.net
  before), files `font/bootstrap-icons.min.css`, `font/fonts/bootstrap-icons.woff2` and `LICENSE` (MIT, The Bootstrap
  Authors).
- Change: the CSS names only the woff2 font (the woff fallback is dropped; every supported browser reads woff2).
- Served by the confined `/ui/assets/{path}` route of `ui/public/index.php`; linked by `ui/tmpl/tool_head.php` (the connector test tools).
