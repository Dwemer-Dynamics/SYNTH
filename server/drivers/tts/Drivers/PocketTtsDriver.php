<?php

// PocketTts speech provider (TTS key "pockettts"). TtsProviderRegistry::load('pockettts') includes and registers it.
// The provider logic is unchanged: it reads the connector's own TTS settings from the legacy globals and writes
// the speech cache exactly as before.

namespace {
    // Any directory directly under the server root: providers build paths as SYNTH_TTS_SCRIPT_DIR/../<path>.
    if (!defined('SYNTH_TTS_SCRIPT_DIR')) define('SYNTH_TTS_SCRIPT_DIR', dirname(__DIR__, 3) . '/drivers');
}

namespace {

require_once dirname(SYNTH_TTS_SCRIPT_DIR) . '/drivers/llm/Native/provider_stream.php';
require_once dirname(SYNTH_TTS_SCRIPT_DIR) . '/managers/TtsStudio/Native/voice_clone_resolver.php';
require_once dirname(SYNTH_TTS_SCRIPT_DIR) . '/managers/TtsStudio/Native/speech_cache.php';


function pockettts_insert_noise($inputString, $noiseArray) {
    // Split the string into words
    $words = explode(' ', $inputString);

	if (!is_array($words))
		return $inputString;
    // Shuffle the noise array to ensure randomness
    shuffle($noiseArray);

    // Calculate the number of insert positions (between words)
    $numInsertPositions = count($words) - 1;

    // Ensure we don't have more noises than insert positions
    $numNoises = min(count($noiseArray), $numInsertPositions);

    // Get a random subset of the insert positions
    $insertPositions = array_rand(array_fill(0, $numInsertPositions, 1), $numNoises);

    // Ensure $insertPositions is an array even if there's only one position
    if (!is_array($insertPositions)) {
        $insertPositions = array($insertPositions);
    }

    // Sort insert positions in descending order to avoid shifting positions
    rsort($insertPositions);

    // Insert the noise elements at the chosen positions
    foreach ($insertPositions as $index => $pos) {
        array_splice($words, $pos + 1, 0, $noiseArray[$index]);
		break; //Comment  to more noise
    }

    // Join the words back into a string
    return implode(' ', $words);
}

if (!defined('POCKETTTS_LEGACY_LOOPBACK_PORT')) {
    define('POCKETTTS_LEGACY_LOOPBACK_PORT', 8024);
}
if (!defined('POCKETTTS_AUDIO_CPP_PORT')) {
    define('POCKETTTS_AUDIO_CPP_PORT', 8086);
}
if (!defined('POCKETTTS_MAX_INLINE_REQUEST_BYTES')) {
    define('POCKETTTS_MAX_INLINE_REQUEST_BYTES', 1048576);
}

if (!function_exists('pockettts_normalize_endpoint_url')) {
    function pockettts_normalize_endpoint_url($url) {
        // Remove trailing slashes
        $url = rtrim((string) $url, '/');
        return $url;
    }
}

function pockettts_scalar_setting($key, $default = '') {
	if (!isset(\Synth\Bootstrap::config('TTS')["POCKETTTS"][$key]) || !is_scalar(\Synth\Bootstrap::config("TTS")["POCKETTTS"][$key])) {
		return $default;
	}

	$value = trim(strval(\Synth\Bootstrap::config("TTS")["POCKETTTS"][$key]));
	return $value !== '' ? $value : $default;
}

function pockettts_endpoint_state(?string $action = null, mixed $arg = null): mixed {
	static $cache = [];
	static $probeOverride = null;

	if ($action === 'reset') {
		$cache = [];
		return null;
	}
	if ($action === 'set_probe') {
		$probeOverride = is_callable($arg) ? $arg : null;
		$cache = [];
		return null;
	}
	if ($action === 'get_probe') {
		return $probeOverride;
	}
	if ($action === 'get_cache') {
		$key = (string) $arg;
		$entry = $cache[$key] ?? null;
		if (is_array($entry) && (microtime(true) - $entry['ts']) < 15.0) {
			return $entry['endpoint'];
		}
		return null;
	}
	if ($action === 'set_cache' && is_array($arg)) {
		$cache[(string) $arg['key']] = [
			'endpoint' => (string) $arg['endpoint'],
			'ts' => microtime(true),
		];
		return $arg['endpoint'];
	}

	return null;
}

function pockettts_reset_endpoint_cache(): void {
	pockettts_endpoint_state('reset');
}

function pockettts_set_port_probe(?callable $probe): void {
	pockettts_endpoint_state('set_probe', $probe);
}

function pockettts_tcp_port_open(string $host, int $port, float $timeoutSeconds = 0.2): bool {
	$probe = pockettts_endpoint_state('get_probe');
	if (is_callable($probe)) {
		return (bool) $probe($host, $port);
	}
	$errno = 0;
	$errstr = '';
	$socket = @fsockopen($host, $port, $errno, $errstr, $timeoutSeconds);
	if (is_resource($socket)) {
		fclose($socket);
		return true;
	}
	return false;
}

function pockettts_is_loopback_legacy_endpoint(string $endpoint): bool {
	$normalized = pockettts_normalize_endpoint_url($endpoint);
	if ($normalized === '') {
		return false;
	}
	$parts = parse_url($normalized);
	if (!is_array($parts)) {
		return false;
	}
	$scheme = strtolower(strval($parts['scheme'] ?? ''));
	$host = strtolower(strval($parts['host'] ?? ''));
	$port = intval($parts['port'] ?? 0);
	$path = rtrim(strval($parts['path'] ?? ''), '/');
	if ($scheme !== 'http'
		|| !in_array($host, ['127.0.0.1', 'localhost'], true)
		|| $port !== POCKETTTS_LEGACY_LOOPBACK_PORT
		|| isset($parts['user']) || isset($parts['pass'])
		|| isset($parts['query']) || isset($parts['fragment'])) {
		return false;
	}

	return $path === '' || $path === '/tts_to_audio';
}

// Resolves stale local Python PocketTTS (:8024) endpoints to DwemerDistro's local audio.cpp server (:8086)
// whenever :8024 is not listening and :8086 is accepting connections. Cached briefly per process.
function pockettts_effective_endpoint($endpoint = null, bool $forceRefresh = false): string {
	$normalized = $endpoint === null
		? pockettts_normalize_endpoint_url(pockettts_scalar_setting('endpoint', ''))
		: pockettts_normalize_endpoint_url($endpoint);
	if ($normalized === '' || !pockettts_is_loopback_legacy_endpoint($normalized)) {
		return $normalized;
	}
	if (!$forceRefresh) {
		$cached = pockettts_endpoint_state('get_cache', $normalized);
		if (is_string($cached)) {
			return $cached;
		}
	}

	$resolved = $normalized;
	if (!pockettts_tcp_port_open('127.0.0.1', POCKETTTS_LEGACY_LOOPBACK_PORT)
		&& pockettts_tcp_port_open('127.0.0.1', POCKETTTS_AUDIO_CPP_PORT)) {
		$resolved = 'http://127.0.0.1:' . POCKETTTS_AUDIO_CPP_PORT;
		if (class_exists('Logger')) {
			\Logger::info("PocketTTS loopback :8024 unavailable; routing to local audio.cpp endpoint {$resolved}");
		}
	}

	pockettts_endpoint_state('set_cache', ['key' => $normalized, 'endpoint' => $resolved]);
	return $resolved;
}

function pockettts_is_audio_cpp($endpoint = null, ?string $apiFormat = null) {
	// Connector mode is per-connector: only read active runtime api_format when neither endpoint nor format is supplied.
	if ($apiFormat === null && $endpoint === null) {
		$apiFormat = pockettts_scalar_setting('api_format', '');
	}
	$configured = strtolower(trim((string) ($apiFormat ?? '')));
	if ($configured !== '') {
		if ($configured === 'audio_cpp') {
			return true;
		}
		if ($configured === 'legacy') {
			return false;
		}
		throw new InvalidArgumentException("PocketTTS uses the unknown api_format \"{$configured}\"; use audio_cpp or legacy.");
	}
	$resolved = rtrim(pockettts_effective_endpoint($endpoint), '/');
	if (str_ends_with($resolved, '/v1/audio/speech')) {
		return true;
	}
	if (str_ends_with($resolved, '/tts_to_audio')) {
		return false;
	}
	return intval(parse_url($resolved, PHP_URL_PORT) ?? 0) === POCKETTTS_AUDIO_CPP_PORT;
}

function pockettts_is_local_endpoint($endpoint = null): bool {
	$endpoint = pockettts_effective_endpoint($endpoint);
	$host = strtolower(strval(parse_url($endpoint, PHP_URL_HOST) ?? ''));
	return in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
}

function pockettts_is_sample_name(string $name): bool {
	return $name !== '' && strpbrk($name, '/\\') === false && $name[0] !== '.' && preg_match('/[\x00-\x1f\x7f]/', $name) !== 1;
}

function pockettts_default_voice(): string {
	return pockettts_scalar_setting('default_voice', 'alba');
}

function pockettts_valid_pcm16_wav(string $path): bool {
	if (!is_file($path) || !is_readable($path) || is_link($path)) {
		return false;
	}
	$info = \Synth\Managers\TtsStudio\VoiceSampleStore::wavInfo($path);
	return is_array($info) && ($info['format'] ?? 0) === 1 && ($info['bits'] ?? 0) === 16 && ($info['data_bytes'] ?? 0) > 0;
}

function pockettts_sample_voice_ref(string $samplePath, $endpoint = null, array $body = [], string $voiceName = ''): array {
	$label = $voiceName !== '' ? $voiceName : basename($samplePath, '.wav');
	if (!pockettts_valid_pcm16_wav($samplePath)) {
		throw new RuntimeException("The voice sample {$label}.wav is unreadable or not a valid WAV file.");
	}
	$endpoint = pockettts_effective_endpoint($endpoint);
	if ($endpoint === '' || pockettts_is_local_endpoint($endpoint)) {
		return ['voice_ref' => $samplePath];
	}
	// Budget the encoded JSON envelope for remote inline base64 WAV (allowing 4/3 base64 growth).
	$envelope = json_encode($body + ['voice_ref' => ['type' => 'base64', 'data' => '']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	if (!is_string($envelope)) {
		throw new RuntimeException('Failed to encode PocketTTS inline request envelope.');
	}
	$maxSampleBytes = intdiv(max(0, POCKETTTS_MAX_INLINE_REQUEST_BYTES - strlen($envelope)), 4) * 3;
	$size = @filesize($samplePath);
	if (!is_int($size) || $size > $maxSampleBytes) {
		$limit = $maxSampleBytes > 0
			? ' Trim it to about ' . max(1, intdiv($maxSampleBytes, 48000)) . ' seconds.'
			: '';
		throw new RuntimeException("The voice sample {$label}.wav is too long for the remote audio.cpp request limit.{$limit}");
	}
	$bytes = @file_get_contents($samplePath);
	if (!is_string($bytes) || strlen($bytes) <= 44 || !str_starts_with($bytes, 'RIFF') || substr($bytes, 8, 4) !== 'WAVE') {
		throw new RuntimeException("The voice sample {$label}.wav is unreadable or not a valid WAV file.");
	}
	return ['voice_ref' => ['type' => 'base64', 'data' => base64_encode($bytes)]];
}

function pockettts_backend_voice_payload($voice, $endpoint = null, array $body = []) {
	$defaultVoice = pockettts_default_voice();
	$voiceId = (string) $voice;
	$name = preg_replace('/\.wav$/i', '', $voiceId);
	// Frozen plans carry an exact immutable sample, including for the local audio.cpp API.
	if (\Synth\Bootstrap::has('SYNTH_ACTIVE_TTS_PLAN')
		&& !array_key_exists($voiceId, \Synth\Bootstrap::config('SYNTH_ACTIVE_TTS_PLAN')['samples'])) {
		throw new RuntimeException('Speech voice was not captured in the queued plan');
	}
	$plannedSample = \Synth\Bootstrap::config('SYNTH_ACTIVE_TTS_PLAN')['samples'][$voiceId] ?? null;
	if (is_array($plannedSample)) {
		return pockettts_sample_voice_ref(strval($plannedSample['path'] ?? ''), $endpoint, $body, $name);
	}
	if ($name === '') {
		return ['voice' => $defaultVoice];
	}
	if (!pockettts_is_sample_name($name)) {
		throw new RuntimeException("The voice \"{$voiceId}\" is not a valid sample name; voices cannot contain path characters.");
	}
	$isLocal = $endpoint === null || $endpoint === '' || pockettts_is_local_endpoint($endpoint);
	if (\Synth\Bootstrap::has('SYNTH_ACTIVE_TTS_PLAN')
		&& array_key_exists($voiceId, \Synth\Bootstrap::config('SYNTH_ACTIVE_TTS_PLAN')['samples'])) {
		return ['voice' => $isLocal ? $defaultVoice : $name];
	}
	$paths = [
		SYNTH_TTS_SCRIPT_DIR . '/../data/voices/' . $name . '.wav',
		'/home/dwemer/pocket-tts/speakers/' . $name . '.wav',
		'/home/dwemer/audio.cpp/speakers/' . $name . '.wav',
	];
	foreach ($paths as $path) {
		if (is_file($path) || is_link($path)) {
			return pockettts_sample_voice_ref($path, $endpoint, $body, $name);
		}
	}

	return ['voice' => $isLocal ? $defaultVoice : $name];
}

// Provision a local clone at the selected Python backend; built-in voices and audio.cpp keep their existing paths.
function pockettts_prepare_voice(string $endpoint, string $voice, ?string $root = null, ?string $apiFormat = null): string|false {
	$plan = \Synth\Bootstrap::config('SYNTH_ACTIVE_TTS_PLAN') ?? null;
	if (is_array($plan) && !array_key_exists($voice, $plan['samples'])) return false;
	$endpoint = pockettts_effective_endpoint($endpoint);
	if (pockettts_is_audio_cpp($endpoint, $apiFormat)) return $voice;
	$root = $root ?? dirname(SYNTH_TTS_SCRIPT_DIR);
	if (is_array($plan)) {
		$snapshot = $plan['samples'][$voice];
		if ($snapshot === null) return $voice;
		$sample = $snapshot['path'];
	} else {
		$sample = synth_resolve_voice_clone_wav($voice, ['root' => $root, 'sync_sample' => false, 'allow_game_scan' => false]);
	}
	if ($sample === '') return $voice;
	$snapshot = synth_voice_clone_snapshot($sample, $root);
	if ($snapshot === null) return false;
	if (is_array($plan) && !hash_equals($plan['samples'][$voice]['sha256'], $snapshot['sha256'])) return false;
	$voiceId = 'synth_' . $snapshot['sha256'];
	if (!synth_sync_voice_clone_sample($voiceId, $snapshot['path'], ['root' => $root, 'driver' => 'pockettts', 'endpoint' => $endpoint, 'verify_remote' => true])) return false;
	return $voiceId;
}

// Builds a PocketTTS request for either the Python or audio.cpp API.
function pockettts_build_request($endpoint, $text, $voice, $language, ?string $apiFormat = null) {
	$endpoint = pockettts_effective_endpoint($endpoint);
	$baseUrl = preg_replace('#(?:/v1/audio/speech|/tts_to_audio)$#', '', rtrim($endpoint, '/'));
	if (pockettts_is_audio_cpp($endpoint, $apiFormat)) {
		$data = [
			'model' => pockettts_scalar_setting('model', 'pocket-tts'),
			'input' => $text,
			'language' => $language ?: 'en',
			'response_format' => 'wav',
		];
		$data = array_merge($data, pockettts_backend_voice_payload($voice, $endpoint, $data));
		$encodedBody = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (!is_string($encodedBody)) {
			throw new RuntimeException('Failed to encode PocketTTS request body.');
		}
		if (is_array($data['voice_ref'] ?? null) && strlen($encodedBody) > POCKETTTS_MAX_INLINE_REQUEST_BYTES) {
			$label = preg_replace('/\.wav$/i', '', (string) $voice);
			throw new RuntimeException("The voice sample {$label}.wav is too long for the remote audio.cpp request limit.");
		}
		return ['url' => $baseUrl . '/v1/audio/speech', 'data' => $data, 'body' => $encodedBody];
	}

	$pocketSpeaker = $voice;
	if (is_string($pocketSpeaker) && preg_match('/\.wav$/i', $pocketSpeaker) && is_file($pocketSpeaker)) {
		$pocketSpeaker = pathinfo($pocketSpeaker, PATHINFO_FILENAME);
	}
	$data = [
		'text' => $text,
		'speaker_wav' => $pocketSpeaker,
		'language' => $language ?: 'en',
	];
	$encodedBody = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	if (!is_string($encodedBody)) {
		throw new RuntimeException('Failed to encode PocketTTS request body.');
	}
	return [
		'url' => $baseUrl . '/tts_to_audio',
		'data' => $data,
		'body' => $encodedBody,
	];
}

function pockettts_post_request(array $request) {
	$content = isset($request['body']) && is_string($request['body'])
		? $request['body']
		: json_encode($request['data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	$options = [
		'http' => [
			'header' => "Content-type: application/json\r\nAccept: audio/wav\r\n",
			'method' => 'POST',
			'content' => $content,
		],
	];
	$context = stream_context_create($options);
	$response = @synth_speech_fetch($request['url'], $context, $http_response_header);
	$responseHeaders = isset($http_response_header) && is_array($http_response_header)
		? $http_response_header
		: [];
	$httpCode = 0;
	if (isset($responseHeaders[0]) && preg_match('/\s(\d{3})(?:\s|$)/', $responseHeaders[0], $matches)) {
		$httpCode = intval($matches[1]);
	}
	return [
		'response' => $response,
		'http_code' => $httpCode,
		'headers' => $responseHeaders,
		'options' => $options,
	];
}

function pockettts_probe_json($url) {
	$ch = curl_init($url);
	curl_setopt_array($ch, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_HTTPHEADER => ['Accept: application/json'],
		CURLOPT_CONNECTTIMEOUT_MS => 350,
		CURLOPT_TIMEOUT_MS => 1000,
	]);
	$response = synth_speech_curl_exec($ch, 1000, $speechHttp);
	$httpCode = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
	curl_close($ch);
	return [
		'ok' => is_string($response) && $httpCode >= 200 && $httpCode < 300,
		'decoded' => is_string($response) ? json_decode($response, true) : null,
	];
}

function pockettts_detect_endpoint_mode($endpoint) {
	$endpoint = pockettts_normalize_endpoint_url($endpoint);
	$endpoint = preg_replace('#/(?:v1/audio/speech|tts_to_audio)/?$#', '', $endpoint);
	$health = pockettts_probe_json($endpoint . '/health');
	$models = $health['ok'] ? pockettts_probe_json($endpoint . '/v1/models') : ['ok' => false, 'decoded' => null];
	if ($health['ok'] && $models['ok']) {
		foreach (($models['decoded']['data'] ?? []) as $model) {
			$modelId = strtolower(trim(strval($model['id'] ?? '')));
			$family = strtolower(trim(strval($model['family'] ?? '')));
			if ($modelId === 'pocket-tts' || $family === 'pocket_tts') {
				return 'audio_cpp';
			}
		}
	}

	$providerInfo = pockettts_probe_json($endpoint . '/provider_info');
	$provider = strtolower(trim(strval($providerInfo['decoded']['provider'] ?? '')));
	if ($providerInfo['ok'] && in_array($provider, ['pockettts', 'pocket_tts', 'pocket-tts'], true)) {
		return 'standard';
	}

	$openApi = pockettts_probe_json($endpoint . '/openapi.json');
	if (!$openApi['ok'] || !is_array($openApi['decoded'])) {
		return '';
	}
	$paths = array_keys(is_array($openApi['decoded']['paths'] ?? null) ? $openApi['decoded']['paths'] : []);
	if (in_array('/languages', $paths, true) || in_array('/get_models_list', $paths, true)) {
		return '';
	}
	if (in_array('/tts_to_audio_form', $paths, true)
		|| (in_array('/tts_to_audio', $paths, true) && in_array('/voices/{voice_id}', $paths, true))) {
		return 'standard';
	}
	return '';
}

function pockettts_should_try_fallback($endpoint, $httpCode) {
	$httpCode = intval($httpCode);
	return $httpCode === 0
		|| (in_array($httpCode, [404, 405], true) && pockettts_detect_endpoint_mode($endpoint) === '');
}

// Finds a compatible PocketTTS service on the same host after a stale known port fails.
function pockettts_find_fallback_endpoint($configuredEndpoint) {
	$normalized = pockettts_normalize_endpoint_url($configuredEndpoint);
	$parts = parse_url($normalized);
	$configuredPort = intval($parts['port'] ?? 0);
	if (!in_array($configuredPort, [8020, 8024, 8086], true) || empty($parts['host'])) {
		return null;
	}
	$scheme = strtolower(strval($parts['scheme'] ?? 'http'));
	if (!in_array($scheme, ['http', 'https'], true)) {
		return null;
	}
	$host = strval($parts['host']);
	if (strpos($host, ':') !== false && $host[0] !== '[') {
		$host = '[' . $host . ']';
	}
	$auth = '';
	if (isset($parts['user'])) {
		$auth = $parts['user'] . (isset($parts['pass']) ? ':' . $parts['pass'] : '') . '@';
	}
	$path = preg_replace(
		'#/(?:v1/audio/speech|tts_to_audio)/?$#',
		'',
		strval($parts['path'] ?? '')
	);
	$path = $path === '/' ? '' : rtrim($path, '/');

	foreach ([8086, 8024, 8020] as $port) {
		if ($port === $configuredPort) {
			continue;
		}
		$candidate = $scheme . '://' . $auth . $host . ':' . $port . $path;
		$mode = pockettts_detect_endpoint_mode($candidate);
		if ($mode === '') {
			continue;
		}
		if ($mode === 'audio_cpp' && !pockettts_is_audio_cpp($candidate)) {
			$candidate .= '/v1/audio/speech';
		}
		return $candidate;
	}
	return null;
}

function pockettts_settings($settings,$resetAfter=false) {
	if (pockettts_is_audio_cpp()) {
		return;
	}

	$url = pockettts_normalize_endpoint_url(\Synth\Bootstrap::config("TTS")["POCKETTTS"]["endpoint"]).'/set_tts_settings';
	$data = json_decode('{
		"stream_chunk_size": 20,
		"temperature": 0.9,
		"speed": 1,
		"length_penalty": 1,
		"repetition_penalty": 5,
		"top_p": 0.85,
		"top_k": 50,
		"enable_text_splitting": true
		}',true);
	
	$finalData=array_merge($data,$settings);
	
	if ($resetAfter)
		\Synth\Bootstrap::setPath('TTS', ["POCKETTTS", "RESET"], true);

	$options = array(
		'http' => array(
			'header' => "Content-type: application/json\r\n" .
						"Accept: application/json\r\n",
			'method' => 'POST',
			'content' => json_encode($finalData)
		)
	);
	$context = stream_context_create($options);
	$result = synth_speech_fetch($url, $context, $http_response_header);
	
	if ($result === FALSE) {
		// Handle error
		Logger::error("Error occurred. ".__FILE__." ".__LINE__." ".__FUNCTION__);
	} else {
		;//ok
	}
}

// convert numbers into Japanese kanji
function pockettts_num2kan_decimal($instr) {
    // Check if the input is exactly 0. Return katakana zero in that case.
    if ($instr === '0') {
        return "\u{30BC}\u{30ED}";
    }

    static $kantbl1 = array(0=>'', 1=>"\u{4E00}", 2=>"\u{4E8C}", 3=>"\u{4E09}", 4=>"\u{56DB}", 5=>"\u{4E94}", 6=>"\u{516D}", 7=>"\u{4E03}", 8=>"\u{516B}", 9=>"\u{4E5D}", '.'=>"\u{FF0E}", '-'=>"\u{FF0D}");
    static $kantbl2 = array(0=>'', 1=>"\u{5341}", 2=>"\u{767E}", 3=>"\u{5343}");
    static $kantbl3 = array(0=>'', 1=>"\u{4E07}", 2=>"\u{5104}", 3=>"\u{5146}", 4=>"\u{4EAC}");

	$outstr = '';
	$len = strlen($instr);
	$m = (int)($len / 4);
	//repeat for each grouping of numbers (single digits, ten thousands, etc)
	for ($i = 0; $i <= $m; $i++) {
		$s2 = '';
		//repeat for each grouping of numbers inside a larger grouping (single digits, tens, hundreds, thousands)
		for ($j = 0; $j < 4; $j++) {
			$pos = $len - $i * 4 - $j - 1;
			if ($pos >= 0) {
				$ch  = substr($instr, $pos, 1);
				if ($ch == ',') continue;       //ignore commas
				$ch1 = isset($kantbl1[$ch]) ? $kantbl1[$ch] : '';
				$ch2 = isset($kantbl2[$j])  ? $kantbl2[$j]  : '';
                // handle case when leading one is present (10 should be ten and not one-ten)
				if ($ch1 != '') {
                    if ($ch1 == "\u{4E00}" && $ch2 != '') $s2 = $ch2 . $s2;
					else                                $s2 = $ch1 . $ch2 . $s2;
				}
			}
		}
		if ($s2 != '')  $outstr = $s2 . $kantbl3[$i] . $outstr;
	}

	return $outstr;
}


}

namespace Synth\Drivers\Tts\Drivers {


    use Logger;

    use Synth\Drivers\Tts\TtsProviderInterface;

    final class PocketTtsDriver implements TtsProviderInterface
    {
        public const KEY = 'pockettts';

        public function key(): string
        {
            return self::KEY;
        }

        /** @return string|false cache path of the synthesized speech, or false when the provider failed */
        public function synthesize($textString, $mood, $stringforhash)
        {

		//pockettts_settings([]); //Check this
		
		if (\Synth\Bootstrap::has('AVOID_TTS_CACHE') && \Synth\Bootstrap::config("AVOID_TTS_CACHE")===false )
			if (synth_speech_cache_valid(SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".wav"))
				return SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".wav";
		
		
		
		$newString=$textString;
		
	    $starTime = microtime(true);

		// Request headers
		$headers = array(
			'Accept: audio/wav',
			'Content-Type: application/json'
		);
		
		$lang=isset(\Synth\Bootstrap::config('TTS')["FORCED_LANG_DEV"])?\Synth\Bootstrap::config("TTS")["FORCED_LANG_DEV"]:\Synth\Bootstrap::config("TTS")["POCKETTTS"]["language"];
		
		
		if ((\Synth\Bootstrap::has('LLM_LANG'))&&(\Synth\Bootstrap::has('LANG_LLM_XTTS'))&&\Synth\Bootstrap::config("LANG_LLM_XTTS")) {
			$lang=\Synth\Bootstrap::config("LLM_LANG");

		}
		
		if (\Synth\Bootstrap::has('PATCH_OVERRIDE_TTS_LANGUAGE'))
        	$lang=\Synth\Bootstrap::config("PATCH_OVERRIDE_TTS_LANGUAGE");

		if (empty($lang))
			$lang=\Synth\Bootstrap::config("TTS")["POCKETTTS"]["language"];

		// Sanitize language code - remove any extra characters from LLM parsing
		// Valid XTTS language codes
		$validLangs = ['en', 'es', 'fr', 'de', 'it', 'pt', 'pl', 'tr', 'ru', 'nl', 'cs', 'ar', 'zh-cn', 'ja', 'hu', 'ko', 'hi'];
		$lang = preg_replace('/[^a-z\-]/i', '', strtolower(trim($lang ?? '')));
		if (!in_array($lang, $validLangs)) {
			Logger::warn("Invalid TTS language code '{$lang}', defaulting to 'en'");
			$lang = 'en';
		}

		// xtts has trouble reading numbers when lang is Japanese
		// PATCH it by converting numbers into kanji, which it can read
		if ($lang == 'ja') {
			$callback=function ($matches) {
				return pockettts_num2kan_decimal($matches[0]);
			};
			// remove commas between digits
			$newString = preg_replace('/(?<=\d),(?=\d)/', '', $newString);
			// replace numbers with kanji
			$newString=preg_replace_callback('/\d+/', $callback, $newString);
		}
	
		// Hook for connector-specific text modifiers.
		if (\Synth\Bootstrap::has('HOOKS') && isset(\Synth\Bootstrap::config('HOOKS')["XTTS_TEXTMODIFIER"]) && is_array(\Synth\Bootstrap::config("HOOKS")["XTTS_TEXTMODIFIER"])) {
			foreach (\Synth\Bootstrap::config("HOOKS")["XTTS_TEXTMODIFIER"] as $hook) {
				Logger::info("Calling hook.".__FILE__." ".__LINE__." ".__FUNCTION__);
				$newString=call_user_func($hook,$newString);
	
			}
		}
		$voice = \Synth\Bootstrap::config("PATCH_OVERRIDE_VOICE")
			?? \Synth\Bootstrap::config("TTS")["FORCED_VOICE_DEV"]
			?? (\Synth\Bootstrap::config("TTS")["POCKETTTS"]["voiceid"] ?? '');

		if (empty($voice))
			$voice = \Synth\Bootstrap::config("TTS")["POCKETTTS"]["voiceid"] ?? '';

		$endpoint = pockettts_effective_endpoint(\Synth\Bootstrap::config("TTS")["POCKETTTS"]["endpoint"] ?? '');
		$apiFormat = pockettts_scalar_setting('api_format', '');
		try {
			$voice = pockettts_prepare_voice($endpoint, strval($voice), null, $apiFormat);
			if ($voice === false) {
				Logger::warn('PocketTTS clone provisioning failed; synthesis was not sent.');
				return false;
			}
			$request = pockettts_build_request($endpoint, $newString, $voice, $lang, $apiFormat);
		} catch (\RuntimeException|\InvalidArgumentException $error) {
			Logger::error('PocketTTS voice or request error: ' . $error->getMessage());
			return false;
		}
		$requestResult = pockettts_post_request($request);
		$response = $requestResult['response'];
		$options = $requestResult['options'];
		$http_response_header = $requestResult['headers'];

		// A frozen reply may retry its captured fallback voice, but must not discover a different service.
		if ($response === false && !\Synth\Bootstrap::has('SYNTH_ACTIVE_TTS_PLAN')
			&& pockettts_should_try_fallback($endpoint, $requestResult['http_code'])) {
			$fallbackEndpoint = pockettts_find_fallback_endpoint($endpoint);
			if ($fallbackEndpoint !== null) {
				$endpoint = $fallbackEndpoint;
				$logEndpoint = preg_replace('#//[^/@]+@#', '//', $endpoint);
				Logger::warn("PocketTTS endpoint unavailable; using compatible endpoint {$logEndpoint}");
				try {
					$request = pockettts_build_request($endpoint, $newString, $voice, $lang, '');
				} catch (\RuntimeException|\InvalidArgumentException $error) {
					Logger::error('PocketTTS fallback request error: ' . $error->getMessage());
					return false;
				}
				$requestResult = pockettts_post_request($request);
				$response = $requestResult['response'];
				$options = $requestResult['options'];
				$http_response_header = $requestResult['headers'];
			}
		}

		if ($response === FALSE && !\Synth\Bootstrap::has('SYNTH_ACTIVE_TTS_PLAN')) {
			// Handle error
			Logger::error("Error occurred. ".__FILE__." ".__LINE__." ".__FUNCTION__);
			
			// Lets try to use standard scheme:
			$codename = str_replace(" ", "_", mb_strtolower(\Synth\Bootstrap::config("SYNTH_NAME"), 'UTF-8'));
			$codename = str_replace("'", "+", $codename);
			$codename=preg_replace('/[^a-zA-Z0-9_+]/u', '', $codename);
			
			try {
				$request = pockettts_build_request($endpoint, $newString, $codename, $lang, $apiFormat);
			} catch (\RuntimeException|\InvalidArgumentException $error) {
				Logger::error('PocketTTS codename retry error: ' . $error->getMessage());
				return false;
			}
			$requestResult = pockettts_post_request($request);
			$response = $requestResult['response'];
			$options = $requestResult['options'];
			$http_response_header = $requestResult['headers'];


		}


		$soundcacheDir = SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache";
		if (!is_dir($soundcacheDir)) {
			@mkdir($soundcacheDir, 0775, true);
			@chmod($soundcacheDir, 0775);
		}

		$configuredFilters = \Synth\Bootstrap::config("TTS_FFMPEG_FILTERS");
		$hasCustomFilters = is_array($configuredFilters) && count($configuredFilters) > 0;
		if ($hasCustomFilters) {
			\Synth\Bootstrap::setAt('TTS_FFMPEG_FILTERS', "adelay", "adelay=150|150");
			$FFMPEG_FILTER='-af "'.implode(",",\Synth\Bootstrap::config("TTS_FFMPEG_FILTERS")).'"';
		} else {
			$FFMPEG_FILTER='';
		}
		
		if (isset(\Synth\Bootstrap::config('TTS')["POCKETTTS"]["RESET"]) && \Synth\Bootstrap::config("TTS")["POCKETTTS"]["RESET"]) {
			pockettts_settings([]);
		}

		// Handle the response
		if ($response !== false ) {
			// Handle the successful response
			$size=strlen($response);
			$fname=$soundcacheDir . "/" . md5(trim($stringforhash)) . ".wav";
			$startTimeTrans = microtime(true);
			$publishedDirectly = !$hasCustomFilters && synth_publish_speech_cache($response, $fname);
			if (!$publishedDirectly) {
				$ffmpegCandidates = array_filter([
					getenv('FFMPEG_PATH') ?: '',
					'C:\\Program Files\\ShareX\\ffmpeg.exe',
					'ffmpeg',
				]);
				$ffmpegPath = 'ffmpeg';
				foreach ($ffmpegCandidates as $candidate) {
					if ($candidate === 'ffmpeg' || file_exists($candidate)) {
						$ffmpegPath = $candidate;
						break;
					}
				}
				$filter=$hasCustomFilters ? implode(',',\Synth\Bootstrap::config('TTS_FFMPEG_FILTERS')) : 'adelay=150|150';
				if (!synth_transcode_speech_cache($response,$fname,$filter,$ffmpegPath)) {
					Logger::error('PocketTTS audio conversion or owned cache publication failed');
					return false;
				}
			}
			$endTimeTrans = microtime(true)-$startTimeTrans;
			
			$textString.=PHP_EOL.print_r($options,true);
			$textString.=PHP_EOL.print_r($http_response_header,true);
			
            if (!\Synth\Bootstrap::config('SYNTH_OMIT_TTS_PAYLOAD_LOGS', false)) {
            file_put_contents($soundcacheDir . "/" . md5(trim($stringforhash)) . ".txt", trim($textString) . "\n$FFMPEG_FILTER\n\rtotal call time:" . (microtime(true) - $starTime) . " ms\n\rffmpeg transcoding: $endTimeTrans secs\n\rsize of wav ($size)\n\rfunction tts($textString,$mood=\"cheerful\",$stringforhash)");
            }
			\Synth\Bootstrap::append('DEBUG_DATA', (microtime(true) - $starTime)." secs in pockettts call");

			if (\Synth\Bootstrap::has('DEVELOP_STORE_AUDIO_FOR_TRANING') && \Synth\Bootstrap::config("DEVELOP_STORE_AUDIO_FOR_TRANING")) {
				$rootPath=$soundcacheDir . "/" ;
				$tfolder=$rootPath."/$voice";
				@mkdir($tfolder);
				copy($fname,$tfolder."/".basename($fname));

			}
			return "soundcache/" . md5(trim($stringforhash)) . ".wav";
			
		} else {
			$textString.=PHP_EOL.print_r($options,true);
			$textString.=PHP_EOL.print_r(isset($http_response_header) ? $http_response_header : 'No HTTP response headers available',true);
			if (!\Synth\Bootstrap::config('SYNTH_OMIT_TTS_PAYLOAD_LOGS', false)) {
			file_put_contents($soundcacheDir . "/" . md5(trim($stringforhash)) . ".err", trim($textString));
			}
            return false;
			
		}

        }
    }
}
