# TtsStudio (voice samples and preview)

Inspects the stored voice samples under `data/voices` and previews an NPC's saved voice.

| Class | Role |
| --- | --- |
| `VoiceSampleStore` | Read-only: lists samples (metadata only), reads WAV headers, tells silent audio from audible, validates voice ids and reference text. Writes nothing. |
| `VoicePreviewManager` | Speaks one short line with an NPC's saved voice through the connector dialogue would use, or (TTS Studio's Audition) one voice ID through one chosen connector. Saves nothing; one preview at a time. |
| `VoicePreviewException` | A failure with the HTTP status and fixed client-facing text the route answers with. |
| `VoiceSampleImport` | Stores a voice sample the plugin sent (`vsx.php`, through `GameEndpoints\VoiceSample`) under its voice lock, or probes one, and syncs it to the voice clone backend. |
| `VoiceCloning` | TTS Studio's provider cloning for one saved connector: a voice server's (XTTS, Chatterbox, PocketTTS, OmniVoice) upload, speaker list, delete and engine check; a cloud provider's (Cartesia, Inworld) clone, re-clone, delete and cached clone IDs through the driver functions. Only `state()` and `localVoices()` make no provider call. |
| `CloudVoiceClone` | Serializes cloud clones (Cartesia, Inworld) for queued speech, ordinary speech and Studio sync. The private sample lock records an upload before submission. A missing, failed or ambiguous listing never authorizes another upload while that record remains. Rebuild and a failed audition keep the old clone, because a captured speech plan may still use it. Only a confirmed Studio delete removes a clone SYNTH made, and only when no speech is queued or running and no other cached voice uses that ID. Forget is refused while speech, syncing or a rebuild is using the provider's bindings. |
| `VoiceSampleUpload` | Stores uploaded `.wav` samples, or those of a `.zip`, in `data/voices`: valid voice ids, readable audible WAVs of at most 8 MiB, replacing only when asked. |
| `TtsStatusRead` | The speech delivery state behind `tts_status.php`: the cached status, the worker job and the ready media checked against the registry. |

Routes: `api/v1/voice/samples.php` (list), `api/v1/voice/preview.php` (preview and audition) and
`api/v1/tts/voice-sample-audio.php` (one stored sample as WAV, for Play sample). `api/v1/tts/cloning.php` answers
`tts/cloning/<provider>[/<action>]` and `tts/voice-samples/upload` (`VoiceCloning`, `VoiceSampleUpload`): reads behind the
management guard, writes behind the edit API's write gate and the dashboard session token. All three are dashboard routes behind
the management guard and the dashboard session token. `api/v1/tts/pronunciations.php` lists and edits the pronunciation
rules through `Native/tts_pronunciation.php` (`SynthTtsPronunciationDictionary`), with the edit API's write gate. Imports
(`vsx.php`, `VoiceSampleImport`) call `VoiceSampleStore::assertAudible()` so a silent decode is refused before storage.

`VoicePreviewManager` reads NPC, profile and connector rows through the legacy `NpcMaster`, `CoreProfile` and
`TTSConnector` classes, and runs one `core_npc_master` query for the Studio picker. They move to the NPC and
connector system entities with the schema redesign. See `docs/VOICE-CLONING.md` for the endpoint contract.
