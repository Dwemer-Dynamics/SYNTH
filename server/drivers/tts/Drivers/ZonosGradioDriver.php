<?php

// ZonosGradio speech provider (TTS key "zonos_gradio"). TtsProviderRegistry::load('zonos_gradio') includes and registers it.
// The provider logic is unchanged: it reads the connector's own TTS settings from the legacy globals and writes
// the speech cache exactly as before.

namespace {
    // Any directory directly under the server root: providers build paths as SYNTH_TTS_SCRIPT_DIR/../<path>.
    if (!defined('SYNTH_TTS_SCRIPT_DIR')) define('SYNTH_TTS_SCRIPT_DIR', dirname(__DIR__, 3) . '/drivers');
}

namespace {

require_once dirname(SYNTH_TTS_SCRIPT_DIR) . '/managers/TtsStudio/Native/speech_cache.php';

require_once dirname(SYNTH_TTS_SCRIPT_DIR) . '/drivers/llm/Native/provider_stream.php';

function getZonosLanguage() {
    $lang=isset(\Synth\Bootstrap::config('TTS')["FORCED_LANG_DEV"])?\Synth\Bootstrap::config("TTS")["FORCED_LANG_DEV"]:\Synth\Bootstrap::config("TTS")["ZONOS_GRADIO"]["language"];

    if (\Synth\Bootstrap::has('PATCH_OVERRIDE_TTS_LANGUAGE'))
        $lang = \Synth\Bootstrap::config("PATCH_OVERRIDE_TTS_LANGUAGE");

    if (empty($lang)) {
        $lang=\Synth\Bootstrap::config("TTS")["ZONOS_GRADIO"]["language"];
    }

    return $lang;
}

function getZonosVoice() {
    $voice=isset(\Synth\Bootstrap::config('TTS')["FORCED_VOICE_DEV"])?\Synth\Bootstrap::config("TTS")["FORCED_VOICE_DEV"]:\Synth\Bootstrap::config("TTS")["ZONOS_GRADIO"]["voiceid"];

    // fallback to herika_name if voiceid is blank
    if (empty($voice)) {
        $voice = str_replace(" ", "_", mb_strtolower(\Synth\Bootstrap::config("SYNTH_NAME"), 'UTF-8'));
        $voice = str_replace("'", "+", $voice);
        $voice=preg_replace('/[^a-zA-Z0-9_+]/u', '', $voice);
    }

    if (\Synth\Bootstrap::has('PATCH_OVERRIDE_VOICE')) {
        $voice=\Synth\Bootstrap::config("PATCH_OVERRIDE_VOICE");
    }

    return $voice;
}

function isVoiceSampleCached($baseURL, $voiceSamplePath, $cachedVoicePath) {
    $getLastModifiedHeader = function($headers) {
        $header_name = 'last-modified:';

        foreach ($headers as $header) {
            // Case-insensitive comparison to check if the header starts with "last-modified:"
            if (stripos($header, $header_name) === 0) {
                // Find the position of the colon and space
                $colon_pos = strpos($header, ': ');
                if ($colon_pos !== false) {
                    // Extract the value after the colon and space
                    return strtotime(substr($header, $colon_pos + 2));
                }
            }
        }

        return -1;
    };

    $cachedFileExists = function($headers) {
        if (isset($headers) && is_array($headers)) {
            // The first header line contains the status code (e.g., "HTTP/1.1 200 OK")
            $status_line = $headers[0];

            // Extract the status code (e.g., "200")
            preg_match('{HTTP\/\S+\s(\d+)}', $status_line, $match);
            $status_code = $match[1] ?? null; // Use null coalescing for safety

            // Check if the status code is 200
            if ($status_code === '200') {
                return true;
            }
        }

        // If we didn't get a 200 status or couldn't get headers
        return false;
    };

    // get contents of the generated audio file
    $options = array(
        'http' => array(
            'method' => 'HEAD',
            "ignore_errors" => true
        )
    );
    $context = stream_context_create($options);
    if (!empty(\Synth\Bootstrap::claimedRequest())) {
        synth_speech_fetch("{$baseURL}/gradio_api/file={$cachedVoicePath}", $context, $cacheHeaders);
    } else {
        $cacheHeaders = @get_headers("{$baseURL}/gradio_api/file={$cachedVoicePath}", 0, $context);
    }

    // check if file exists in zonos cache
    if (!$cachedFileExists($cacheHeaders)) {
        return false;
    }

    // get last modified timestamp of the local voice sample
    $voiceSampleModifiedTime = @filemtime($voiceSamplePath);
    if (!$voiceSampleModifiedTime) {
        return false;
    }

    // get last modified timestamp of the cached voice sample
    $cacheLastModifiedTime = $getLastModifiedHeader($cacheHeaders);
    if ($cacheLastModifiedTime === -1) {
        return false;
    }

    return $voiceSampleModifiedTime <= $cacheLastModifiedTime;
}

function uploadFileToGradio($baseURL, $voiceSamplePath) {
    if (!file_exists($voiceSamplePath)) {
        return false;
    }

    $cfile = new CURLFile(realpath($voiceSamplePath), mime_content_type($voiceSamplePath), basename($voiceSamplePath));

    $postData = [
        "files" => $cfile,
    ];

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, "{$baseURL}/gradio_api/upload");
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

    $response = synth_speech_curl_exec($ch, 60000, $speechHttp);

    if ($speechHttp['errno']) {
        return false;
    }

    curl_close($ch);

    // response is something like ["/tmp/gradio/randomalphanumeric/TheNarrator.wav"]
    return json_decode($response);
}

function setCachedVoicePath($cachedVoicePath) {
    $hashedname=md5(\Synth\Bootstrap::config("SYNTH_NAME"));
    $confFilePath = SYNTH_TTS_SCRIPT_DIR.DIRECTORY_SEPARATOR."..".DIRECTORY_SEPARATOR."conf".DIRECTORY_SEPARATOR."conf_$hashedname.php";

    // regex to retrieve the current cachedVoicePath
    $pattern = '/\$TTS\[\"ZONOS_GRADIO\"\]\[\"cached_voice_path\"\]\s*=\s*(".*"|\'.*\');/';
    $confContent = file_get_contents($confFilePath);
    preg_match_all($pattern, $confContent, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

    // replace the last instance of cachedVoicePath with the new path
    if (!empty($matches)) {
        $lastMatch = end($matches);
        $startPosition = $lastMatch[0][1];
        $length = strlen($lastMatch[0][0]);
        $replacement = "\$TTS[\"ZONOS_GRADIO\"][\"cached_voice_path\"]='$cachedVoicePath';";
        $updatedContent = substr_replace($confContent, $replacement, $startPosition, $length);
        file_put_contents($confFilePath, $updatedContent);
    }
}

function getZonosEmotions($mood) {
    // defaults
    $emotions = array(
        "response_tone_happiness" => 0.05,
        "response_tone_sadness" => 0.05,
        "response_tone_disgust" => 0.05,
        "response_tone_fear" => 0.05,
        "response_tone_surprise" => 0.05,
        "response_tone_anger" => 0.05,
        "response_tone_other" => 0.05,
        "response_tone_neutral" => 0.05
    );

    // First check if we have emotion values in the LAST_LLM_RESPONSE global variable
    if (\Synth\Bootstrap::has('LAST_LLM_RESPONSE')) {
        foreach ($emotions as $emotion => $default) {
            if (isset(\Synth\Bootstrap::config('LAST_LLM_RESPONSE')[$emotion])) {
                // Ensure the value is between 0 and 1
                $value = floatval(\Synth\Bootstrap::config("LAST_LLM_RESPONSE")[$emotion]);
                $emotions[$emotion] = max(0, min(1, $value));
            }
        }
    }

    // Adjust emotions based on the mood parameter if provided
    if (!empty($mood) && $mood !== "default") {
        // Handle multiple moods separated by pipe character
        $moodArray = explode('|', $mood);
        $primaryMood = trim($moodArray[0]); // Use the first mood as primary

        // Simple mapping of moods to emotion adjustments
        switch (strtolower($primaryMood)) {
            case "happy":
            case "cheerful":
            case "joyful":
            case "excited":
            case "playful":
            case "amused":
                $emotions["response_tone_happiness"] = 0.8;
                $emotions["response_tone_neutral"] = 0.2;
                break;

            case "sad":
            case "melancholy":
            case "depressed":
            case "gloomy":
            case "sorrowful":
                $emotions["response_tone_sadness"] = 0.8;
                $emotions["response_tone_neutral"] = 0.2;
                break;

            case "angry":
            case "furious":
            case "irritated":
            case "annoyed":
            case "enraged":
                $emotions["response_tone_anger"] = 0.8;
                $emotions["response_tone_neutral"] = 0.2;
                break;

            case "fearful":
            case "scared":
            case "terrified":
            case "anxious":
            case "nervous":
                $emotions["response_tone_fear"] = 0.8;
                $emotions["response_tone_neutral"] = 0.2;
                break;

            case "surprised":
            case "shocked":
            case "astonished":
            case "amazed":
                $emotions["response_tone_surprise"] = 0.8;
                $emotions["response_tone_neutral"] = 0.2;
                break;

            case "disgusted":
            case "repulsed":
            case "revolted":
                $emotions["response_tone_disgust"] = 0.8;
                $emotions["response_tone_neutral"] = 0.2;
                break;

            case "sarcastic":
            case "sardonic":
            case "mocking":
            case "teasing":
            case "smug":
            case "smirking":
                $emotions["response_tone_happiness"] = 0.4;
                $emotions["response_tone_other"] = 0.4;
                $emotions["response_tone_neutral"] = 0.2;
                break;

            case "whispering":
            case "quiet":
                // For whispering, we don't change emotions but this will be handled by the mood parameter
                break;

            case "neutral":
            case "default":
            case "calm":
                $emotions["response_tone_neutral"] = 1.0;
                $emotions["response_tone_happiness"] = 0.0;
                $emotions["response_tone_sadness"] = 0.0;
                $emotions["response_tone_disgust"] = 0.0;
                $emotions["response_tone_fear"] = 0.0;
                $emotions["response_tone_surprise"] = 0.0;
                $emotions["response_tone_anger"] = 0.0;
                $emotions["response_tone_other"] = 0.0;
                break;

            case "seductive":
            case "sexy":
            case "flirtatious":
            case "lovely":
                $emotions["response_tone_happiness"] = 0.5;
                $emotions["response_tone_other"] = 0.3;
                $emotions["response_tone_neutral"] = 0.2;
                break;

            case "assertive":
            case "confident":
            case "determined":
                $emotions["response_tone_neutral"] = 0.6;
                $emotions["response_tone_other"] = 0.4;
                break;

            case "kindly":
            case "gentle":
            case "compassionate":
                $emotions["response_tone_happiness"] = 0.4;
                $emotions["response_tone_neutral"] = 0.6;
                break;

            // Default case - use neutral if no specific mapping
            default:
                // Keep default emotions
                break;
        }
    }

    // Log the emotion values being used
    /*
    Logger::trace("Using emotions for TTS generation (mood: $mood):");
    foreach ($emotions as $emotion => $value) {
        $emotion_name = str_replace("response_tone_", "", $emotion);
        Logger::trace("Emotion: $emotion_name: $value");
    }
    */

    return $emotions;
}

function generateAudioFromZonos($baseURL, $voice, $cachedVoicePath, $textString, $emotions) {
    $data = array(
        'data' => [
            \Synth\Bootstrap::coalescePath('TTS', ['ZONOS_GRADIO', 'model'], "Zyphra/Zonos-v0.1-hybrid"), // Zyphra/Zonos-v0.1-transformer or Zyphra/Zonos-v0.1-hybrid
            $textString, // the dialogue to be generated
            \Synth\Bootstrap::coalescePath('TTS', ['ZONOS_GRADIO', 'language'], "en-us"), // en-us, ja, de, etc
            array( // speaker audio
                "meta" => array (
                    "_type" => "gradio.FileData"
                ),
                "mime_type" => "audio/wav",
                "orig_name" => "{$voice}.wav",
                "path" => $cachedVoicePath,
                "url" => "{$baseURL}/gradio_api/file={$cachedVoicePath}"
            ),
            null, // prefix audio (could use a 100ms silence wav for example)
            $emotions["response_tone_happiness"],
            $emotions["response_tone_sadness"],
            $emotions["response_tone_disgust"],
            $emotions["response_tone_fear"],
            $emotions["response_tone_surprise"],
            $emotions["response_tone_anger"],
            $emotions["response_tone_other"],
            $emotions["response_tone_neutral"],
            0.7, // vq score
            24000, // fmax (hz)
            \Synth\Bootstrap::coalescePath('TTS', ['ZONOS_GRADIO', 'pitch_std'], 45) , // pitch std
            \Synth\Bootstrap::coalescePath('TTS', ['ZONOS_GRADIO', 'speaking_rate'], 14.6), // speaking rate
            4, // dnsmos overall slider
            false, // denoise speaker?
            \Synth\Bootstrap::coalescePath('TTS', ['ZONOS_GRADIO', 'cfg_scale'], 4.5), // cfg scale
            0, // top p
            0, // min k
            0, // min p
            0.5, // linear (set to 0 to disable unified sampling)
            0.4, // confidence
            0, // quadratic
            420, // seed
            true, // randomize seed
            [
                "emotion" // unconditional keys
            ]
        ]
    );

    // call to /generate_audio
    $options = array(
        'http' => array(
            'header' => "Content-Type: application/json\r\n" .
                        "Accept: application/json\r\n",
            'method' => 'POST',
            'content' => json_encode($data)
        )
    );
    $context = stream_context_create($options);
    $response = synth_speech_fetch("{$baseURL}/gradio_api/call/generate_audio", $context, $http_response_header);
    // response is something like {"event_id":"randomalphanumeric"}
    return json_decode($response);
}

function getGenerateAudioResultsFromZonos($baseURL, $event_id) {
    $options = array(
        'http' => array(
            'header' => "Content-Type: application/json\r\n" .
                        "Content: application/json\r\n",
            'method' => 'GET'
        )
    );
    $context = stream_context_create($options);
    $response = synth_speech_fetch("{$baseURL}/gradio_api/call/generate_audio/{$event_id}", $context, $http_response_header);

    // extract json from within the response
    $startPos = strpos($response, '{');
    $endPos = strrpos($response, '}');
    $jsonString = substr($response, $startPos, ($endPos - $startPos) + 1);
    return json_decode($jsonString);
}

function getZonosFileContents($baseURL, $generatedAudioPath) {
    // get contents of the generated audio file
    $options = array(
        'http' => array(
            'header' => "Content-Type: application/json\r\n" .
                        "Content: application/json\r\n",
            'method' => 'GET'
        )
    );
    $context = stream_context_create($options);
    return synth_speech_fetch("{$baseURL}/gradio_api/file={$generatedAudioPath}", $context, $http_response_header);
}

// Applies substitutes for words Zonos has trouble pronouncing. Only affects pronunciation, not the subtitles in game
function applyZonosWordSubstitutes($textString, $lang) {
    // Add more to this list as needed.
    $replacements = array(
        "en-us" => [
            "Jarl" => "Yarl"
        ]
    );
    if (isset($replacements[$lang])) {
        foreach ($replacements[$lang] as $from => $to) {
            $textString = str_ireplace($from, $to, $textString);
        }
    }

    return $textString;
}

}

namespace Synth\Drivers\Tts\Drivers {


    use Logger;

    use Synth\Drivers\Tts\TtsProviderInterface;

    final class ZonosGradioDriver implements TtsProviderInterface
    {
        public const KEY = 'zonos_gradio';

        public function key(): string
        {
            return self::KEY;
        }

        /** @return string|false cache path of the synthesized speech, or false when the provider failed */
        public function synthesize($textString, $mood, $stringforhash)
        {
        // skip generation if the generated audio already exists in cache
        if (\Synth\Bootstrap::has('AVOID_TTS_CACHE') && \Synth\Bootstrap::config("AVOID_TTS_CACHE")===false )
            if (file_exists(SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".wav"))
                return SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".wav";

        $starTime = microtime(true);

        $emotions = getZonosEmotions($mood);
        $lang = getZonosLanguage();
        $voice = getZonosVoice();
        $textString = applyZonosWordSubstitutes($textString, \Synth\Bootstrap::coalescePath('TTS', ['ZONOS_GRADIO', 'language'], "en-us"));

        $baseURL = rtrim(\Synth\Bootstrap::config("TTS")["ZONOS_GRADIO"]["endpoint"], '/');
        $voiceSamplePath = "/var/www/html/synth/data/voices/{$voice}.wav";
        $cachedVoicePath = \Synth\Bootstrap::coalescePath('TTS', ['ZONOS_GRADIO', 'cached_voice_path'], "");

        // POST the voice sample to zonos if it doesn't already exist
        // but avoid caching the player_tts voice
        if (\Synth\Bootstrap::has('PATCH_OVERRIDE_VOICE') || !$cachedVoicePath || !isVoiceSampleCached($baseURL, $voiceSamplePath, $cachedVoicePath)) {
            $respObj = uploadFileToGradio($baseURL, $voiceSamplePath);
            if (is_array($respObj) && isset($respObj[0])) {
                $cachedVoicePath = $respObj[0];
            } else {
                Logger::error("could not upload {$voice}.wav to zonos_gradio");
                return false;
            }

            // save the path of the cached file to the npc's profile
            if (!\Synth\Bootstrap::has('PATCH_OVERRIDE_VOICE')) {
                setCachedVoicePath($cachedVoicePath);
            }
        }

        // POST request to /generate_audio
        $respObj = generateAudioFromZonos($baseURL, $voice, $cachedVoicePath, $textString, $emotions);
        if (!$respObj) {
            Logger::error("could not generate audio from zonos_gradio");
            return false;
        }

        // GET generate_audio result using the event_id
        $respObj = getGenerateAudioResultsFromZonos($baseURL, $respObj->event_id);
        if (!$respObj) {
            Logger::error("could not retrieve generate_audio results from zonos_gradio");
            return false;
        }

        // GET file contents of generated audio
        $response = getZonosFileContents($baseURL, $respObj->path);

        if (\Synth\Bootstrap::config("TTS_FFMPEG_FILTERS") && is_array(\Synth\Bootstrap::config("TTS_FFMPEG_FILTERS"))) {
            \Synth\Bootstrap::setAt('TTS_FFMPEG_FILTERS', "adelay", "adelay=150|150");
            $FFMPEG_FILTER='-af "'.implode(",",\Synth\Bootstrap::config("TTS_FFMPEG_FILTERS")).'"';

        } else {
            $FFMPEG_FILTER='-filter:a "adelay=150|150"';
        }

        // Handle the response
        if ($response !== false ) {
            // Handle the successful response
            $size=strlen($response);
            $fname=SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".wav";

            $startTimeTrans = microtime(true);
            $filter=!empty(\Synth\Bootstrap::config('TTS_FFMPEG_FILTERS')) && is_array(\Synth\Bootstrap::config('TTS_FFMPEG_FILTERS'))
                ? implode(',',\Synth\Bootstrap::config('TTS_FFMPEG_FILTERS')) : 'adelay=150|150';
            if (!synth_transcode_speech_cache($response,$fname,$filter)) {
                Logger::error('zonos_gradio audio conversion or owned cache publication failed');
                return false;
            }
            $endTimeTrans = microtime(true)-$startTimeTrans;

            if (!\\Synth\\Bootstrap::config('SYNTH_OMIT_TTS_PAYLOAD_LOGS', false)) {
            file_put_contents(SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".txt", trim($textString) . "\n$FFMPEG_FILTER\n\rtotal call time:" . (microtime(true) - $starTime) . " ms\n\rffmpeg transcoding: $endTimeTrans secs\n\rsize of wav ($size)\n\rfunction tts($textString,$mood=\"cheerful\",$stringforhash)");
            }
            \Synth\Bootstrap::append('DEBUG_DATA', (microtime(true) - $starTime)." secs in zonos_gradio call");
            return "soundcache/" . md5(trim($stringforhash)) . ".wav";

        } else {
            $textString.=print_r($http_response_header,true);
            if (!\\Synth\\Bootstrap::config('SYNTH_OMIT_TTS_PAYLOAD_LOGS', false)) {
            file_put_contents(SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".err", trim($textString));
            }
            return false;

        }

        }
    }
}
