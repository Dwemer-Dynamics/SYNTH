<?php

// Thin hook: resolves model, language and key, then the SttWrapper "deepgram" driver does the call.
// API-DOC https://developers.deepgram.com/docs/getting-started-with-pre-recorded-audio
require_once dirname(__DIR__) . '/SttWrapper.php';

$localPath = dirname(__DIR__, 3) . '/';
require_once($localPath . "lib/runtime_bootstrap.php");
synthRuntimeBootstrapIfNeeded($localPath, [
    'load_general_settings' => true,
    'load_stt_connector' => true,
]);
require_once($localPath . "lib/chat_helper_functions.php");


function stt($filePath)
{

    if (!\Synth\Bootstrap::has('db') || !\Synth\Bootstrap::db())
        \Synth\Bootstrap::set('db', new sql());

    // Recheck the selected row at send time, including deletion or revocation since projection.
    try {
        $id = synthGetGeneralSettingInt('GLOBAL_STT_CONNECTOR_ID', 0);
        $settings = \Synth\Bootstrap::config('STT')['DEEPGRAM'] ?? [];
        if ($id > 0) {
            if (($settings['CONNECTOR_BINDING']['id'] ?? null) !== $id) {
                return '';
            }
            $connector = new \Synth\Core\DbManager\Connectors\STTConnector();
            $row = $connector->getById($id);
            if (!$row || $connector->normalizeDriverValue($row['driver'] ?? '') !== 'deepgram') {
                return '';
            }
            $apiKey = $connector::deepgramKey($row, $binding);
            // Local accounts have no revision. Also compare the secret already projected for this request.
            if ($binding !== $settings['CONNECTOR_BINDING'] || !hash_equals($settings['API_KEY'] ?? '', $apiKey)) {
                return '';
            }
        } else {
            if (!empty($settings['CONNECTOR_SELECTED'])) {
                return '';
            }
            $apiKey = trim($settings['API_KEY'] ?? '');
            if ($apiKey === '') {
                $apiKey = \Synth\Core\DbManager\Connectors\STTConnector::deepgramKey([]);
            }
        }
    } catch (\Throwable $e) {
        return '';
    }
    if ($apiKey === '') {
        return '';
    }

    return \Synth\Drivers\Stt\SttWrapper::transcribeOrEmpty('deepgram', [
        'model' => $settings['MODEL'] ?? "none",
        'language' => $settings['LANG'] ?? "en",
        'api_key' => $apiKey,
    ], new \Synth\Drivers\Stt\SttRequest($filePath));
}
