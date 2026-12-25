#ifndef SYNTH_EXTERNAL_API_H
#define SYNTH_EXTERNAL_API_H
#include <stdint.h>

/* Native x64 ABI. Obtain SYNTH_GetExternalAPI from the already-loaded SYNTH.dll
 * or SYNTHVR.dll. No game pointers, URLs or engine commands cross it.
 * Version 1 returns SynthExternalAPIV1. Version 2 returns SynthExternalAPIV2, whose
 * first fields are the version 1 table; it adds mod context events and plugin actions.
 * Version 3 returns SynthExternalAPIV3, whose first fields are the version 2 table; it adds mouth busy marks.
 * Version 4 returns SynthExternalAPIV4, whose first fields are the version 3 table; it adds animation-busy and
 * speech-lock controls for third-party mod scenes.
 * Version 5 returns SynthExternalAPIV5, whose first fields are the version 4 table; it adds cached server plugin
 * status/settings readers and settings-changed listener registration.
 * Spec: docs/design/NATIVE-EVENT-API.md. */
#define SYNTH_EXTERNAL_API_VERSION_1 1u
#define SYNTH_EXTERNAL_API_VERSION_2 2u
#define SYNTH_EXTERNAL_API_VERSION_3 3u
#define SYNTH_EXTERNAL_API_VERSION_4 4u
#define SYNTH_EXTERNAL_API_VERSION_5 5u
#define SYNTH_EXTERNAL_API_VERSION SYNTH_EXTERNAL_API_VERSION_5
#define SYNTH_EXTERNAL_SPEAK_EXACT 1u
#define SYNTH_EXTERNAL_COMMENT 2u
#define SYNTH_EXTERNAL_REACT 3u
#define SYNTH_EXTERNAL_ASK 4u
#define SYNTH_EXTERNAL_OPEN_PROMPT 5u
#define SYNTH_EXTERNAL_ACCEPTED 0u
#define SYNTH_EXTERNAL_INVALID 1u
#define SYNTH_EXTERNAL_UNAVAILABLE 2u
#define SYNTH_EXTERNAL_STALE 3u
#define SYNTH_EXTERNAL_BUSY 4u
/* complete_action outcomes. */
#define SYNTH_PLUGIN_ACTION_SUCCEEDED 0u
#define SYNTH_PLUGIN_ACTION_FAILED 1u
#define SYNTH_PLUGIN_ACTION_REJECTED 2u

typedef struct SynthExternalRequestV1 {
    uint32_t size;
    uint32_t kind;
    uint32_t actor_form_id;
    uint32_t reserved;
    uint64_t epoch;
    char text[1001];
} SynthExternalRequestV1;

typedef struct SynthExternalAPIV1 {
    uint32_t size;
    uint32_t version;
    uint64_t (*get_epoch)(void); /* Zero means admission is unavailable. */
    uint32_t (*submit)(const SynthExternalRequestV1* request);
} SynthExternalAPIV1;

/* One line NPCs may see in their prompts. source is your mod id and name your event: each a
 * lowercase ASCII letter, then at most 31 lowercase letters, digits or underscores. text is
 * 1 to 400 bytes of UTF-8 without control characters. SYNTH copies all three before returning. */
typedef struct SynthContextEventV2 {
    uint32_t size; /* sizeof(SynthContextEventV2) */
    uint32_t reserved; /* zero */
    const char* source;
    const char* name;
    const char* text;
} SynthContextEventV2;

/* One call of a registered action, on the game thread. Every pointer is valid only during the call. */
typedef struct SynthPluginActionCallV2 {
    uint32_t size; /* sizeof(SynthPluginActionCallV2) */
    uint32_t actor_form_id; /* the NPC the model chose; never the player */
    const char* request_id; /* pass to complete_action, once */
    const char* action_id; /* the id you registered */
    const char* argument; /* "" when the action declares none or the model left it empty */
} SynthPluginActionCallV2;

typedef void (*SynthPluginActionCallbackV2)(const SynthPluginActionCallV2* call, void* context);

/* An action the model may choose for an NPC. id is "<mod>.<action>": a mod id of 1 to 24 and an
 * action of 1 to 32 characters, each a lowercase ASCII letter then lowercase letters, digits or
 * underscores. description (1 to 300 bytes) tells the model when to choose it. argument is NULL
 * for no argument, or 1 to 200 bytes describing the one optional text argument. SYNTH copies the
 * text; callback and context must stay valid while the game runs. */
typedef struct SynthPluginActionV2 {
    uint32_t size; /* sizeof(SynthPluginActionV2) */
    uint32_t reserved; /* zero */
    const char* id;
    const char* description;
    const char* argument;
    SynthPluginActionCallbackV2 callback;
    void* context;
} SynthPluginActionV2;

typedef struct SynthExternalAPIV2 {
    uint32_t size;
    uint32_t version;
    uint64_t (*get_epoch)(void);
    uint32_t (*submit)(const SynthExternalRequestV1* request);
    /* Any thread. Accepted means queued for the next world event batch, not delivered. */
    uint32_t (*send_context_event)(const SynthContextEventV2* event);
    /* Any thread, before a save loads: a session offers the actions registered when it starts.
     * At most 16 actions, each id once. Invalid for a bad or repeated id, busy when full. */
    uint32_t (*register_action)(const SynthPluginActionV2* action);
    /* Any thread, once per call: outcome is a SYNTH_PLUGIN_ACTION_* value and detail NULL or at
     * most 200 bytes of UTF-8 the NPC is told. Invalid for an unknown, finished or expired request. */
    uint32_t (*complete_action)(const char* request_id, uint32_t outcome, const char* detail);
} SynthExternalAPIV2;

typedef struct SynthExternalAPIV3 {
    uint32_t size;
    uint32_t version;
    uint64_t (*get_epoch)(void);
    uint32_t (*submit)(const SynthExternalRequestV1* request);
    uint32_t (*send_context_event)(const SynthContextEventV2* event);
    uint32_t (*register_action)(const SynthPluginActionV2* action);
    uint32_t (*complete_action)(const char* request_id, uint32_t outcome, const char* detail);
    /* Any thread. Mark an NPC busy (busy nonzero) while your animation uses its mouth, such as a kiss or an eating
     * scene, and clear it when done. While marked, SYNTH holds that NPC's lines up to [Audio] MouthBusyWaitSeconds,
     * then skips them. A mark lasts until cleared or the next load. Invalid for 0 or the player, unavailable before
     * a session starts, busy when 256 NPCs are marked. */
    uint32_t (*set_mouth_busy)(uint32_t actor_form_id, uint32_t busy);
    /* Any thread. 1 while the NPC is marked in the current load, else 0. */
    uint32_t (*is_mouth_busy)(uint32_t actor_form_id);
} SynthExternalAPIV3;

typedef struct SynthExternalAPIV4 {
    uint32_t size;
    uint32_t version;
    uint64_t (*get_epoch)(void);
    uint32_t (*submit)(const SynthExternalRequestV1* request);
    uint32_t (*send_context_event)(const SynthContextEventV2* event);
    uint32_t (*register_action)(const SynthPluginActionV2* action);
    uint32_t (*complete_action)(const char* request_id, uint32_t outcome, const char* detail);
    uint32_t (*set_mouth_busy)(uint32_t actor_form_id, uint32_t busy);
    uint32_t (*is_mouth_busy)(uint32_t actor_form_id);
    /* Any thread. While busy is nonzero, SYNTH sends actor_form_id no talking gestures, action idles or drunk
     * stumbles. Stays until cleared or the next load. Invalid for 0 or the player, unavailable before a session
     * starts, busy when 256 NPCs are marked. */
    uint32_t (*set_animation_busy)(uint32_t actor_form_id, uint32_t busy);
    /* Any thread. 1 while the NPC is marked animation-busy in the current load, else 0. */
    uint32_t (*is_animation_busy)(uint32_t actor_form_id);
    /* Any thread. While locked is nonzero, SYNTH skips new AI lines for actor_form_id (a line already playing
     * finishes). Stays until cleared or the next load. Invalid for 0 or the player, unavailable before a session
     * starts, busy when 256 NPCs are locked. */
    uint32_t (*set_locked)(uint32_t actor_form_id, uint32_t locked);
    /* Any thread. 1 while the NPC is locked from talking in the current load, else 0. */
    uint32_t (*is_locked)(uint32_t actor_form_id);
} SynthExternalAPIV4;

/* One settings-changed notification delivered on the game thread after PluginSync caches new non-secret values.
 * Every pointer is valid only during the callback. Secrets never reach the game. */
typedef struct SynthPluginSettingsChangedV5 {
    uint32_t size; /* sizeof(SynthPluginSettingsChangedV5) */
    uint32_t changed_count; /* total settings changed by the save */
    const char* plugin_id; /* canonical plugin id, e.g. "my-plugin" */
    const char* event_name; /* "SYNTH_Plugin_<snake>_SettingsChanged" */
    const char* changed_csv; /* comma-joined changed non-secret setting keys (cut at a key within 4 KiB) */
} SynthPluginSettingsChangedV5;

typedef void (*SynthPluginSettingsChangedCallbackV5)(const SynthPluginSettingsChangedV5* event, void* context);

typedef struct SynthExternalAPIV5 {
    uint32_t size;
    uint32_t version;
    uint64_t (*get_epoch)(void);
    uint32_t (*submit)(const SynthExternalRequestV1* request);
    uint32_t (*send_context_event)(const SynthContextEventV2* event);
    uint32_t (*register_action)(const SynthPluginActionV2* action);
    uint32_t (*complete_action)(const char* request_id, uint32_t outcome, const char* detail);
    uint32_t (*set_mouth_busy)(uint32_t actor_form_id, uint32_t busy);
    uint32_t (*is_mouth_busy)(uint32_t actor_form_id);
    uint32_t (*set_animation_busy)(uint32_t actor_form_id, uint32_t busy);
    uint32_t (*is_animation_busy)(uint32_t actor_form_id);
    uint32_t (*set_locked)(uint32_t actor_form_id, uint32_t locked);
    uint32_t (*is_locked)(uint32_t actor_form_id);
    /* Any thread. Copies the cached version of plugin_id into out_buffer (NUL-terminated).
     * Returns byte length written excluding NUL, or 0 when unknown or out_capacity is too small. */
    uint32_t (*get_plugin_version)(const char* plugin_id, char* out_buffer, uint32_t out_capacity);
    /* Any thread. 1 when plugin_id is enabled and its version is at least min_version (NULL or "" for any), else 0. */
    uint32_t (*is_plugin_enabled)(const char* plugin_id, const char* min_version);
    /* Any thread. Copies the stringified cached non-secret setting into out_buffer (NUL-terminated).
     * Returns byte length written excluding NUL, or 0 when unknown, empty, or out_capacity is too small. */
    uint32_t (*get_plugin_setting)(const char* plugin_id, const char* key, char* out_buffer, uint32_t out_capacity);
    /* Any thread. Typed readers of cached non-secret plugin settings; return default_value when unknown or another type. */
    int32_t (*get_plugin_setting_int)(const char* plugin_id, const char* key, int32_t default_value);
    float (*get_plugin_setting_float)(const char* plugin_id, const char* key, float default_value);
    uint32_t (*get_plugin_setting_bool)(const char* plugin_id, const char* key, uint32_t default_value);
    /* Any thread. Registers a game-thread settings-changed listener for plugin_id (NULL or "" listens to all plugins).
     * Returns SYNTH_EXTERNAL_ACCEPTED, SYNTH_EXTERNAL_INVALID, or SYNTH_EXTERNAL_BUSY. */
    uint32_t (*register_settings_listener)(const char* plugin_id, SynthPluginSettingsChangedCallbackV5 callback, void* context);
    /* Any thread. Removes a previously registered (callback, context) listener. */
    uint32_t (*unregister_settings_listener)(SynthPluginSettingsChangedCallbackV5 callback, void* context);
} SynthExternalAPIV5;

/* For version 2, 3, 4 or 5, cast the result to the matching SynthExternalAPIV* struct after checking size. */
typedef const SynthExternalAPIV1* (*SynthGetExternalAPIFn)(uint32_t version);
#endif
