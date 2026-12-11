# Setup

`Synth\Managers\Setup\Quickstart` serves Settings > Quickstart (`/ui/quickstart`, R13d; it replaced `ui/quickstart.php`,
`ui/local_llm_quickstart.php` and `ui/api/local_llm_setup.php`).

- `state()`: whether the OpenRouter and Deepgram keys are saved (never the keys), the TTS and STT choices, Player2 for
  every LLM, the other connectors in Global Settings and the local model setup without its key.
- `save()`: Save and Continue. It checks the keys and services first, then saves the keys (a blank field keeps the saved
  key), Player2, the TTS service (the default profiles, profiles without one and those on the old preferred connector
  move to it; `ProfileDao::applyQuickstartTts`) and the STT service, in the classic page's order and with its rules.
- `probeMiniMe()`: one GET to MiniMe's fixed local address.

The local model's Test and Apply call `drivers/llm/Native/local_llm_setup.php` unchanged. Routes: `GET`/`POST
/api/v1/setup/quickstart`, `POST /api/v1/setup/minime-probe` and `POST /api/v1/setup/local-llm/{test|save}`
(`api/v1/setup/quickstart.php`; the edit API write gate and the session token on every POST).
