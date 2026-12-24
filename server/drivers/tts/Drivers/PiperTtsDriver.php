<?php

// PiperTts speech provider (TTS key "piper-tts"). TtsProviderRegistry::load('piper-tts') includes and registers it.
// The provider logic is unchanged: it reads the connector's own TTS settings from the legacy globals and writes
// the speech cache exactly as before.

namespace {
    // Any directory directly under the server root: providers build paths as SYNTH_TTS_SCRIPT_DIR/../<path>.
    if (!defined('SYNTH_TTS_SCRIPT_DIR')) define('SYNTH_TTS_SCRIPT_DIR', dirname(__DIR__, 3) . '/drivers');
}

namespace {

require_once dirname(SYNTH_TTS_SCRIPT_DIR) . '/managers/TtsStudio/Native/speech_cache.php';

require_once dirname(SYNTH_TTS_SCRIPT_DIR) . '/drivers/llm/Native/provider_stream.php';

if (!function_exists('piper_tts_synthesis_url')) {
	function piper_tts_synthesis_url($endpoint) {
		$endpoint = rtrim(trim(strval($endpoint)), '/');
		if ($endpoint === '') {
			$endpoint = 'http://127.0.0.1:5000';
		}
		return substr($endpoint, -11) === '/synthesize' ? $endpoint : $endpoint . '/synthesize';
	}
}

}

namespace Synth\Drivers\Tts\Drivers {


    use Logger;

    use Synth\Drivers\Tts\TtsProviderInterface;

    final class PiperTtsDriver implements TtsProviderInterface
    {
        public const KEY = 'piper-tts';

        public function key(): string
        {
            return self::KEY;
        }

        /** @return string|false cache path of the synthesized speech, or false when the provider failed */
        public function synthesize($textString, $mood, $stringforhash)
        {

		if (\Synth\Bootstrap::has('AVOID_TTS_CACHE') && \Synth\Bootstrap::config("AVOID_TTS_CACHE")===false )
			if (file_exists(SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".wav"))
				return SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".wav";
		
		$newString = $textString;
		
	    $starTime = microtime(true);

		$url = piper_tts_synthesis_url(\Synth\Bootstrap::config("TTS")["PIPERTTS"]["endpoint"] ?? '');

		/*
		$lang = isset(\Synth\Bootstrap::config("TTS")["FORCED_LANG_DEV"]) ? \Synth\Bootstrap::config("TTS")["FORCED_LANG_DEV"] : \Synth\Bootstrap::config("TTS")["PIPERTTS"]["language"];
		
		if (isset(\Synth\Bootstrap::config("PATCH_OVERRIDE_TTS_LANGUAGE")))
        	$lang = \Synth\Bootstrap::config("PATCH_OVERRIDE_TTS_LANGUAGE");

		if (empty($lang))
			$lang = \Synth\Bootstrap::config("TTS")["PIPERTTS"]["language"] ?? "EN";
		*/
		
		$voice = \Synth\Bootstrap::config("TTS")["FORCED_VOICE_DEV"] ?? (\Synth\Bootstrap::config("TTS")["PIPERTTS"]["voiceid"] ?? "en_US-amy-low");
		if (empty($voice))
			$voice = \Synth\Bootstrap::config("TTS")["PIPERTTS"]["voiceid"] ?? "en_US-amy-low";

		$speaker_name = trim(\Synth\Bootstrap::config("TTS")["PIPERTTS"]["speaker"] ?? "");
		$speaker_id = intval(\Synth\Bootstrap::config("TTS")["PIPERTTS"]["speaker_id"] ?? 0);
	
        if (\Synth\Bootstrap::has('PATCH_OVERRIDE_VOICE')) {
			$voice = \Synth\Bootstrap::config("PATCH_OVERRIDE_VOICE");
			$speaker_id = intval(\Synth\Bootstrap::config("PATCH_OVERRIDE_VOICE_ID") ?? 0);
		}

        // Normalize special narrator voice id
        if (is_string($voice) && strtolower($voice) === 'thenarrator') {
            $voice = 'default_male';
        }

		$timescale = floatval(\Synth\Bootstrap::config("TTS")["PIPERTTS"]["length_scale"] ?? 1.0);
		if ($timescale > 4.0)
			$timescale = 4.0;
		elseif ($timescale < 0.2)
			$timescale = 0.2;

		$noise_scale = floatval(\Synth\Bootstrap::config("TTS")["PIPERTTS"]["noise_scale"] ?? 1.0);
		if ($noise_scale > 1.0)
			$noise_scale = 1.0;
		elseif ($noise_scale < 0.1)
			$noise_scale = 0.0;

		$noise_w_scale = floatval(\Synth\Bootstrap::config("TTS")["PIPERTTS"]["noise_w_scale"] ?? 1.0);
		if ($noise_w_scale > 1.0)
			$noise_w_scale = 1.0;
		elseif ($noise_w_scale < 0.1)
			$noise_w_scale = 0.0;

		$data = array(
			'text' => $newString,
			'voice' => $voice,
			'length_scale' => $timescale
		);

		if ($noise_scale > 0.001)
			$data['noise_scale'] = $noise_scale; // optional
		if ($noise_w_scale > 0.001)
			$data['noise_w_scale'] = $noise_w_scale; // optional
		if (strlen($speaker_name) > 0)
			$data['speaker'] = $speaker_name; // optional
		if ($speaker_id > 0)
			$data['speaker_id'] = $speaker_id; // optional, overrides speaker

		$j_data = json_encode($data);
		//error_log(" pipertts json: $j_data - dbg "); // debug
		$options = array(
			'http' => array(
				'header' => "Content-type: application/json\r\n" .
							//"Accept: application/json\r\n",
							'Accept: audio/wav',
				'method' => 'POST',
				'content' => $j_data
			)
		);
		$context = stream_context_create($options);
		$response = synth_speech_fetch($url, $context, $http_response_header);


		if (\Synth\Bootstrap::has('TTS_FFMPEG_FILTERS') && is_array(\Synth\Bootstrap::config("TTS_FFMPEG_FILTERS"))) {
			\Synth\Bootstrap::setAt('TTS_FFMPEG_FILTERS', "adelay", "adelay=150|150");
			$FFMPEG_FILTER='-af "'.implode(",",\Synth\Bootstrap::config("TTS_FFMPEG_FILTERS")).'"';

			//if (isset(\Synth\Bootstrap::config("TTS_FFMPEG_FILTERS")["tempo"])) 
			//	error_log(" filter: $FFMPEG_FILTER - exec trace ".__FILE__." ".__LINE__." ".__FUNCTION__);
        } else {
			$FFMPEG_FILTER='-filter:a "adelay=150|150"';
		}
		
		// Handle the response
		if ($response !== false ) {
			// Handle the successful response
			$size = strlen($response);
			$fname = SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".wav";
			
			$startTimeTrans = microtime(true);
			$filter=!empty(\Synth\Bootstrap::config('TTS_FFMPEG_FILTERS')) && is_array(\Synth\Bootstrap::config('TTS_FFMPEG_FILTERS'))
			    ? implode(',',\Synth\Bootstrap::config('TTS_FFMPEG_FILTERS')) : 'adelay=150|150';
			if (!synth_transcode_speech_cache($response,$fname,$filter)) {
			    Logger::error('piper-tts audio conversion or owned cache publication failed');
			    return false;
			}
			$endTimeTrans = microtime(true)-$startTimeTrans;
			
            if (!\\Synth\\Bootstrap::config('SYNTH_OMIT_TTS_PAYLOAD_LOGS', false)) {
            file_put_contents(SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".txt", trim($textString) . "\n$FFMPEG_FILTER\n\rtotal call time:" . (microtime(true) - $starTime) . " ms\n\rffmpeg transcoding: $endTimeTrans secs\n\rsize of wav ($size)\n\rfunction tts($textString,$mood=\"cheerful\",$stringforhash)");
            }
			\Synth\Bootstrap::append('DEBUG_DATA', (microtime(true) - $starTime)." secs in Piper-TTS call, voice id={$voice} / {$speaker_name} / {$speaker_id}.");

			/* if (isset(\Synth\Bootstrap::config("DEVELOP_STORE_AUDIO_FOR_TRANING")) && \Synth\Bootstrap::config("DEVELOP_STORE_AUDIO_FOR_TRANING")) {
				$rootPath=SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" ;
				$tfolder=$rootPath."/$voice";
				@mkdir($tfolder);
				copy($fname,$tfolder."/".basename($fname));

			}*/
			return "soundcache/" . md5(trim($stringforhash)) . ".wav";
			
		} else {
			Logger::error("PiperTTS: error occurred. ".__FILE__." ".__LINE__." ".__FUNCTION__);
			$textString.=print_r($http_response_header,true);
			if (!\\Synth\\Bootstrap::config('SYNTH_OMIT_TTS_PAYLOAD_LOGS', false)) {
			file_put_contents(SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".err", trim($textString));
			}
            return false;
			
		}

        }
    }
}
