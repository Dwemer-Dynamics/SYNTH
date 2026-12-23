<?php

// Loads Narrator with the protocol state helpers its file requires.
class_exists(\Synth\Core\DbManager\Settings\Narrator::class);

// Build the saved connector and installed voice choices used by pronunciation previews.
function synthTtsPronunciationPreviewOptions(string $enginePath): array
{
    $enginePath = rtrim($enginePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $ttsConnector = new \Synth\Core\DbManager\Connectors\TTSConnector();
    $connectors = [];
    foreach ($ttsConnector->readAll() as $row) {
        $id = intval($row['id'] ?? 0);
        $driver = $ttsConnector->normalizeDriverValue($row['driver'] ?? '');
        if ($id <= 0 || $driver === '' || $driver === 'none') {
            continue;
        }
        $connectors[] = [
            'id' => $id,
            'label' => trim(strval($row['label'] ?? '')),
            'driver' => $driver,
        ];
    }

    $voices = [];
    $voiceFiles = glob($enginePath . 'data' . DIRECTORY_SEPARATOR . 'voices' . DIRECTORY_SEPARATOR . '*.wav');
    if (is_array($voiceFiles)) {
        foreach ($voiceFiles as $voiceFile) {
            $voice = trim(pathinfo($voiceFile, PATHINFO_FILENAME));
            if ($voice !== '') {
                $voices[strtolower($voice)] = $voice;
            }
        }
    }
    natcasesort($voices);
    $voices = array_values($voices);

    $narrator = new \Synth\Core\DbManager\Settings\Narrator();
    $configuredVoice = trim(strval($narrator->get('voiceid') ?? \Synth\Core\DbManager\Settings\Narrator::CANONICAL_NAME));
    $defaultVoice = '';
    foreach ($voices as $voice) {
        if (strcasecmp($voice, $configuredVoice) === 0) {
            $defaultVoice = $voice;
            break;
        }
    }
    if ($defaultVoice === '') {
        foreach ($voices as $voice) {
            if (strcasecmp($voice, \Synth\Core\DbManager\Settings\Narrator::CANONICAL_NAME) === 0) {
                $defaultVoice = $voice;
                break;
            }
        }
    }
    if ($defaultVoice === '' && !empty($voices)) {
        $defaultVoice = strval($voices[0]);
    }

    $defaultConnectorId = 0;
    $profileId = $narrator->getProfileId();
    if ($profileId !== null && $profileId > 0) {
        $profile = (new \Synth\Core\DbManager\Dao\TtsStudioDao(\Synth\Bootstrap::db()))->profileTtsConnector(intval($profileId));
        $defaultConnectorId = intval($profile['tts_connector_id'] ?? 0);
    }
    if ($defaultConnectorId <= 0) {
        $profile = (new \Synth\Core\DbManager\Dao\TtsStudioDao(\Synth\Bootstrap::db()))->defaultNarratorTtsConnector();
        $defaultConnectorId = intval($profile['tts_connector_id'] ?? 0);
    }

    $availableConnectorIds = array_map(static fn(array $row): int => intval($row['id']), $connectors);
    if (!in_array($defaultConnectorId, $availableConnectorIds, true)) {
        $defaultConnectorId = intval($connectors[0]['id'] ?? 0);
    }

    return [
        'connectors' => $connectors,
        'voices' => $voices,
        'default_connector_id' => $defaultConnectorId,
        'default_voice' => $defaultVoice,
    ];
}
