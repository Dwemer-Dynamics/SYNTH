# DwemerDistro Assistant

Control Panel → Diagnostics → Server Logs → DwemerDistro Assistant. Pair explicitly, check the engine, then Ask. Pair registers only synth_runtime and synth_help. The former reports PHP and extension readiness, the latter describes local diagnosis. No arguments, log exports, save access, settings writes, service operations or game actions. Core separately supplies ddistro_read. Core keeps messages and responses in Launcher history. Diagnose remains independent.

## Local administration

An administrator must first opt in on a trusted, loopback-only installation. Use the actual web worker group and a dedicated SYNTH identity. Example for www-data, with PORT and PATH replaced by the verified local listener and mounted path ending in /api/v1/assistant/tool.

```sh
ddistro_api register synth --kind web --token-file /etc/dwemerdistro/assistant-clients/synth.token --group www-data
ddistro_api callback synth --port PORT --path PATH
```

Registration rotates credentials. Do not run it at startup. Use the existing Core token group if shared, and ensure only trusted web processes can read it. Root must prepare /run/synth-assistant (root, 0755) and an initially empty regular file turn (web worker owner, 0600) at boot. Keep the directory unwritable by the worker. Never truncate an active file. Require PHP cURL, at least two web workers and a direct callback without redirects or proxy headers. Core must be running with a supported web engine. A configured callback flag cannot prove routing. Verify delivery separately.

One installation supports one active turn. Pairing replaces an idle tab. Idle access expires after 15 minutes. Polling keeps running access alive for one minute at a time. Disconnect revokes local access and asks Core to cancel any known request. The panel distinguishes a requested cancellation from a negative or unknown reply. A request does not confirm cancellation.

Failed turns show Core’s answer as plain text. An unknown turn outcome ends the pairing. Check Launcher history before reconnecting. Closing the page stops polling. It does not guarantee cancellation. On lost replies check Launcher history before resubmitting. No automatic resubmission.

For administrative removal clear the callback with `ddistro_api callback synth --clear`, revoke with `ddistro_api revoke synth` and retire the dedicated token and runtime file. Revocation alone leaves the token file in place.
