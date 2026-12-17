# Assistant settings and dashboard eligibility

Global Settings uses the existing guarded presets GET to decide whether to show local menu search. It needs the active dashboard session, local management access and readable settings. Only the visibility boolean reaches the menu. Other pages keep their ordinary links. The search text stays in the browser and choosing a result clicks the existing menu link. Menu search sends no chat requests and grants no permissions.

Global Settings → Models → Assistant edits seven global preferences. Save All writes them as one batch separate from ordinary settings. The assistant/settings endpoint checks the dashboard session token on reads and writes. Saves also require an origin, the edit request header and a current revision. A conflict preserves the draft. Copy it before reloading.

After a successful enabled change, the current page rechecks menu visibility. Browsers supporting BroadcastChannel also notify other open settings pages to recheck. The notification contains no settings and cannot enable help by itself. Other browsers require a reload in peer tabs.

Only an authorized settings editor may call save. Validate the dashboard session, origin, edit permission and request before passing a typed subset and a trusted connector catalogue lookup. Reject missing IDs and mismatched connector kinds. One ConfigManager batch writes the supplied fields.

Global general rows use the assistant. prefix. No profile or NPC overlays, generic editor definitions or schema changes. Missing rows default to enabled and in_game true, name Assistant, both connector IDs null, voice empty and brain distro. Null IDs store empty text. A blank voice uses the speech connector default. An unset speech connector follows NPC speech routing. An unset local chat connector calls for the large background model then the default background model. A stale explicit selection must fail closed. No routing runs here.

## Dashboard contract

- Start with menu_help_authorized false. Require the server's management access and dashboard session checks before reading settings. On denial or read failure keep it false. Never substitute defaults on an exception.
- Pass AssistantSettings::read() to AssistantEligibility::dashboard with the trusted dashboard decision. Map only visible to menu_help_authorized. Disabled hides the assistant. The in_game setting is independent and grants no dashboard or game authority.
- Menu search uses already visible links only. It needs no provider, remote check or consent. Neither the settings array nor connector metadata belongs in the template.
- For a future turn, recompute on the server at dispatch. The four optional flags default to false. Never bind them from request fields. localReady requires a usable selected chat model including any required credentials. launcherReady requires a compatible available Launcher. Use trusted readiness information without probing a provider on page load.
- localConsent and launcherConsent require separate explicit approval for this user, turn, destination, model and redacted payload. A local engine may use a remote provider. Missing, expired, revoked or mismatched consent denies dispatch. A routing or content change requires fresh approval. Never fall back across engines.
- can_send describes eligibility for the selected text provider only. It grants no edit, speech, tool, plan or game permission. Never include credentials or session tokens in model input or output.
