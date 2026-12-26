<?php

declare(strict_types=1);

namespace Synth\Managers\VisualContext;

// One visual capture from itt.php, after its request and runtime were validated: replays a stored answer, checks the
// published image, claims the capture durably, then stores it, crops an NPC portrait or describes the scene. Moved
// from the root script unchanged. Failures are thrown (SynthVisualRequestException, SynthMediaException or any
// other) for the endpoint to record on the claimed capture and answer.
final class CaptureProcessor
{
    // Restrict missing-only writes to flat v2 portraits before any capture is claimed.
    public static function validateAutomaticPortrait(array $request): void
    {
        if (array_key_exists('only_if_missing', $request)
            && ($request['protocol_version'] !== 2 || $request['only_if_missing'] !== true
                || $request['runtime_variant'] !== 'flat' || $request['interaction_mode'] !== 'npc_portrait')) {
            throw new \SynthVisualRequestException(422, 'invalid_visual_request', 'Automatic portraits require flat v2.');
        }
    }

    // Grant isolated manual portraits only on flat v2 init with all required media/portrait capabilities.
    public static function supportsIsolatedRender(array $event, string $status): bool
    {
        return ($event['type'] ?? '') === 'init'
            && ($event['protocol_version'] ?? 1) === 2
            && ($event['runtime_variant'] ?? '') === 'flat'
            && str_starts_with($status, 'init_')
            && str_ends_with($status, '_accepted')
            && array_diff(
                ['synth.isolated_render.v1', 'media.image.upload', 'visual_context.capture', 'visual_context.portrait'],
                $event['capabilities'] ?? []
            ) === [];
    }

    // An isolated image belongs only to the frozen actor or player; never accept scenes.
    public static function validateIsolatedPortrait(array $request, bool $native): void
    {
        if (($request['perspective'] ?? '') !== 'isolated') {
            return;
        }
        $mode = $request['interaction_mode'] ?? '';
        $isPlayer = $mode === 'player_portrait';
        if (!$native
            || !in_array($mode, ['npc_portrait', 'player_portrait'], true)
            || ($request['media']['content_type'] ?? '') !== 'image/jpeg'
            || ($request['media']['size'] ?? 0) > 2097152
            || (array_key_exists('nearby_actors', $request) && $request['nearby_actors'] !== [])
            || (array_key_exists('visual_type', $request) && $request['visual_type'] !== ($isPlayer ? 'player' : 'actor'))
            || (array_key_exists('visual_key', $request) && $request['visual_key'] !== '')) {
            throw new \SynthVisualRequestException(422, 'invalid_visual_request', 'Isolated images require a flat NPC or player portrait.');
        }
    }

    /** True on flat v2 init with isolated render support when the playthrough has no automatic player portrait yet or has a refresh queued. */
    public static function playerPortraitNeeded(array $event, string $status): bool
    {
        if (!self::supportsIsolatedRender($event, $status)) {
            return false;
        }
        $playthroughId = trim((string) ($event['playthrough_id'] ?? $event['player']['playthrough_id'] ?? ''));
        if ($playthroughId === '') {
            return false;
        }

        return PlayerPortraitMeta::needsCapture($playthroughId);
    }

    /** @param string $enginePath server root with a trailing separator */
    public function __construct(private string $enginePath, private object $db)
    {
    }

    /**
     * Returns the HTTP status, the ok flag and the extra response fields. $recordId is set as soon as the capture is
     * claimed, so the caller can record a later failure on it.
     *
     * @return array{0: int, 1: bool, 2: array}
     */
    public function process(array $request, int &$recordId): array
    {
        $enginePath = $this->enginePath;
        $db = $this->db;
        $canonical = synth_visual_canonical_json($request);
        $requestHash = hash('sha256', $canonical);
        $existing = synthVisualContextFindCapture($request['capture_id']);
        if ($existing) {
            return self::replay($existing, $requestHash);
        }

        // A background place look (place_describe) is described only while the setting is on and the place has none; a
        // known or unnamed place, or one past the hour or session limit, is answered here, before anything is stored and without a vision call. The frame the game
        // uploaded for it is then referenced by nothing, so it is dropped again (a replay of this request answers the same).
        $placeDescribe = $request['interaction_mode'] === VisionLooks::PLACE_MODE;
        if ($placeDescribe) {
            $placeKey = VisionLooks::placeKey((string) ($request['world']['worldspace'] ?? ''), (string) ($request['world']['location'] ?? ''));
            if (!VisionLooks::backgroundPlacesEnabled()) {
                self::logInfo('background place_describe refused: VISION_BACKGROUND_PLACES is off (place=' . ($placeKey !== '' ? $placeKey : 'unnamed') . ')');
                throw new \SynthVisualRequestException(409, 'place_vision_disabled', 'Background place looks are off.');
            }
            $skip = VisionLooks::placeSkipReason($request['world']['worldspace'], $request['world']['location'],
                (string) $request['session_id']);
            if ($skip !== '') {
                self::logInfo('background place_describe skipped: reason=' . $skip . ' place=' . ($placeKey !== '' ? $placeKey : 'unnamed'));
                self::dropPlaceUpload($enginePath, $db, $request['media']);
                return [200, true, ['code' => $skip]];
            }
        }
        // A background NPC look (npc_describe) follows the same rule for its subject.
        // Note: npc_portrait / player_portrait (including isolated Afterglow renders) never enter this gate.
        $npcDescribe = $request['interaction_mode'] === VisionLooks::NPC_MODE;
        // A view picture (npc_view) shows what its subject sees, under its own cooldown and hourly limit.
        $npcView = $request['interaction_mode'] === NpcView::MODE;
        $lookNpc = null;
        if ($npcDescribe || $npcView) {
            $subjectLabel = trim((string) ($request['subject']['display_name'] ?? $request['subject']['form_id'] ?? 'unknown'));
            if ($npcDescribe && !VisionLooks::backgroundNpcsEnabled()) {
                self::logInfo('background npc_describe refused: VISION_BACKGROUND_NPCS is off (subject=' . $subjectLabel . ')');
                throw new \SynthVisualRequestException(409, 'npc_vision_disabled', 'Background NPC looks are off.');
            }
            if ($npcView && !NpcView::enabled()) {
                self::logInfo('background npc_view refused: NPC_VIEW_PICTURE_MODE is off (subject=' . $subjectLabel . ')');
                throw new \SynthVisualRequestException(409, 'npc_view_disabled', 'NPC view pictures are off.');
            }
            $lookNpc = \Synth\Core\DbManager\Dao\NpcDao::current($db)
                ->rowByActorIdentity(synth_protocol_actor_identity_id($db, $request['subject']));
            $skip = $npcView
                ? NpcView::skipReason($lookNpc !== null, $request['subject'], (string) $request['session_id'], (int) $request['world']['game_time_ticks'])
                : VisionLooks::npcSkipReason($lookNpc === null ? null : (int) $lookNpc['id'],
                    trim((string) $request['subject']['playthrough_id']), (string) $request['session_id']);
            if ($skip !== '') {
                self::logInfo('background ' . $request['interaction_mode'] . ' skipped: reason=' . $skip . ' subject=' . $subjectLabel);
                self::dropPlaceUpload($enginePath, $db, $request['media']);
                return [200, true, ['code' => $skip]];
            }
        }

        $media = synth_media_resolve($enginePath, $request['media']['media_id'], [
            'image/jpeg', 'image/png', 'image/webp',
        ]);
        if (!hash_equals($media['sha256'], $request['media']['sha256'])
            || $media['content_type'] !== $request['media']['content_type']
            || $media['size'] !== $request['media']['size']) {
            throw new \SynthVisualRequestException(409, 'media_reference_mismatch', 'Media reference does not match the published object.');
        }
        $mediaRow = \Synth\Core\DbManager\Dao\MediaObjectDao::current($db)->delivery(strval($media['media_id']));
        if (!$mediaRow || strval($mediaRow['state'] ?? '') !== 'ready'
            || strval($mediaRow['content_type'] ?? '') !== $media['content_type']
            || intval($mediaRow['byte_length'] ?? -1) !== $media['size']
            || !hash_equals(strval($mediaRow['sha256'] ?? ''), $media['sha256'])) {
            throw new \SynthVisualRequestException(409, 'media_not_ready', 'Media object is not ready for visual processing.', true);
        }

        $imageInfo = @getimagesize($media['path']);
        $width = intval($imageInfo[0] ?? 0);
        $height = intval($imageInfo[1] ?? 0);
        $detectedMime = strtolower(strval($imageInfo['mime'] ?? ''));
        if ($width < 1 || $height < 1 || $width > 8192 || $height > 8192
            || ($width * $height) > 32000000 || $detectedMime !== $media['content_type']) {
            throw new \SynthVisualRequestException(422, 'invalid_image', 'Published media is not a valid bounded image.');
        }

        if ($request['perspective'] === 'isolated' && ($width !== 512 || $height !== 768)) {
            throw new \SynthVisualRequestException(422, 'invalid_image', 'Isolated portraits must be 512 by 768.');
        }

        $subject = is_array($request['subject'] ?? null) ? $request['subject'] : [];
        $actorIdentityId = $subject !== [] ? synth_protocol_actor_identity_id($db, $subject) : 0;
        $correlation = [
            'request_id' => $request['request_id'],
            'turn_id' => $request['turn_id'],
            'generation' => $request['generation'],
            'speaker_identity_id' => $actorIdentityId,
        ];
        if ($request['perspective'] !== 'isolated') synth_media_register($db, $media, $correlation);
        $world = $request['world'];
        $subjectType = synthVisualContextSubjectType($request['visual_type'] ?? ($subject !== [] ? 'actor' : 'scene'));
        $subjectName = synthVisualContextText($subject['display_name'] ?? '', 300);
        $subjectKey = synthVisualContextText($request['visual_key'] ?? '', 500);
        if ($subjectKey === '') {
            $subjectKey = $subject !== []
                ? 'actor:fo4:' . strtolower($subject['playthrough_id'] . ':' . $subject['origin_plugin'] . ':' . $subject['form_id'])
                : 'scene:' . strtolower($world['worldspace'] . ':' . $world['location'] . ':' . $world['cell_form_id']);
        }

        // This durable claim is committed before any connector/network work begins.
        $recordId = synthVisualContextStore([
            'capture_id' => $request['capture_id'],
            'session_id' => $request['session_id'],
            'request_id' => $request['request_id'],
            'turn_id' => $request['turn_id'],
            'generation' => $request['generation'],
            'runtime_variant' => $request['runtime_variant'],
            'interaction_mode' => $request['interaction_mode'],
            'actor_identity_id' => $actorIdentityId,
            'media_id' => $media['media_id'],
            'request_sha256' => $requestHash,
            'subject_type' => $subjectType,
            'subject_key' => $subjectKey,
            'subject_name' => $subjectName,
            'plugin' => $subject['origin_plugin'] ?? '',
            'refid' => $subject['form_id'] ?? '',
            'cell_id' => $world['cell_form_id'],
            'worldspace_id' => $world['worldspace_form_id'],
            'location_name' => $world['location'],
            'worldspace_name' => $world['worldspace'],
            'image_path' => '',
            'image_sha256' => $media['sha256'],
            'description' => '',
            'perspective' => $request['perspective'],
            'metadata' => $request,
        ]);
        if ($recordId < 1) {
            $existing = synthVisualContextFindCapture($request['capture_id']);
            if (!$existing) {
                if ($request['perspective'] === 'isolated') {
                    throw new \SynthVisualRequestException(409, 'portrait_upload_missing', 'No matching pending portrait upload.');
                }
                throw new \RuntimeException('Visual request claim could not be persisted.');
            }
            return self::replay($existing, $requestHash);
        }

        if ($request['perspective'] === 'isolated') synth_media_register($db, $media, $correlation);
        \Logger::phaseStart('itt', [
            'capture_id' => $request['capture_id'],
            'mode' => $request['interaction_mode'],
            'media_id' => $media['media_id'],
            'bytes' => $media['size'],
            'width' => $width,
            'height' => $height,
        ]);

        if ($request['interaction_mode'] === 'player_portrait') {
            $portraitBytes = self::portraitJpeg($media['path'], $width, $height);
            synth_visual_validate_runtime($db, $request);
            $portraitMedia = synth_media_publish_bytes($enginePath, $portraitBytes, 'image/jpeg');
            synth_media_register($db, $portraitMedia, [
                'request_id' => $request['request_id'],
                'turn_id' => $request['turn_id'],
                'generation' => $request['generation'],
                'speaker_identity_id' => $actorIdentityId,
            ]);
            $portraitReference = [
                'schema' => 'synth.media.v1',
                'media_id' => $portraitMedia['media_id'],
                'content_type' => $portraitMedia['content_type'],
                'sha256' => $portraitMedia['sha256'],
                'size' => $portraitMedia['size'],
            ];
            $playthroughId = (string) ($subject['playthrough_id'] ?? '');
            $extra = [
                'record_id' => $recordId,
                'actor' => $subject,
                'portrait_media' => $portraitReference,
            ];
            self::complete($request, $recordId, 200, true, $extra, ['media_id' => $portraitMedia['media_id']],
                static function () use ($playthroughId, $recordId, $portraitMedia): void {
                    if ($playthroughId !== '') {
                        PlayerPortraitMeta::recordAutomatic($playthroughId, $recordId, (string) $portraitMedia['media_id']);
                    }
                });
            self::logInfo('portrait stored: mode=player_portrait perspective=' . $request['perspective'] . ' record_id=' . $recordId);
            \Logger::phaseEnd('itt', ['capture_id' => $request['capture_id'], 'record_id' => $recordId]);
            return [200, true, $extra];
        }

        if ($request['interaction_mode'] === 'npc_portrait') {
            $npcData = \Synth\Core\DbManager\Dao\NpcDao::current($db)->rowByActorIdentity((int)$actorIdentityId);
            if (!$npcData) {
                throw new \SynthVisualRequestException(404, 'npc_profile_not_found', 'Targeted NPC profile was not found for this actor identity.');
            }
            $isIsolated = ($request['perspective'] ?? '') === 'isolated';
            $onlyIfMissing = ($request['only_if_missing'] ?? false) === true;

            if ($isIsolated && $onlyIfMissing) {
                $extra = ['record_id' => $recordId, 'actor' => $subject];
                $outcome = 'stored';
                $portraitReference = null;
                $publishDerivative = static function () use ($enginePath, $db, $media, $width, $height, $request, $actorIdentityId, &$portraitReference): string {
                    $portraitBytes = self::portraitJpeg($media['path'], $width, $height);
                    $portraitMedia = synth_media_publish_bytes($enginePath, $portraitBytes, 'image/jpeg');
                    synth_media_register($db, $portraitMedia, [
                        'request_id' => $request['request_id'],
                        'turn_id' => $request['turn_id'],
                        'generation' => $request['generation'],
                        'speaker_identity_id' => $actorIdentityId,
                    ]);
                    $portraitReference = [
                        'schema' => 'synth.media.v1',
                        'media_id' => $portraitMedia['media_id'],
                        'content_type' => $portraitMedia['content_type'],
                        'sha256' => $portraitMedia['sha256'],
                        'size' => $portraitMedia['size'],
                    ];
                    return $portraitMedia['media_id'];
                };
                self::complete($request, $recordId, 200, true, $extra, [], static function (array $fields) use (
                    $enginePath,
                    $db,
                    $actorIdentityId,
                    $publishDerivative,
                    $recordId,
                    $subject,
                    &$portraitReference,
                    &$extra,
                    &$outcome
                ): array {
                    $selection = \Synth\Core\Entities\System\Npc::selectOrPublishCapturedPortrait(
                        $db,
                        (int) $actorIdentityId,
                        $publishDerivative,
                        true
                    );
                    if ($selection['outcome'] === 'missing') {
                        throw new \SynthVisualRequestException(404, 'npc_profile_not_found', 'Targeted NPC profile was not found for this actor identity.');
                    }
                    if ($selection['outcome'] === 'kept') {
                        $outcome = 'kept';
                        $keptExtra = [
                            'record_id' => $recordId,
                            'actor' => $subject,
                            'code' => 'portrait_kept',
                        ];
                        $keptReference = self::portraitMediaReference($enginePath, $db, $selection['media_id']);
                        if ($keptReference !== null) {
                            $keptExtra['portrait_media'] = $keptReference;
                        }
                        $extra = $keptExtra;
                        $fields['media_id'] = '';
                        $fields['image_sha256'] = '';
                        $fields['response_payload'] = [
                            'http_status' => 200,
                            'ok' => true,
                            'extra' => $extra,
                        ];
                        return $fields;
                    }
                    $extra = [
                        'record_id' => $recordId,
                        'actor' => $subject,
                        'portrait_media' => $portraitReference,
                    ];
                    $fields['response_payload'] = [
                        'http_status' => 200,
                        'ok' => true,
                        'extra' => $extra,
                    ];
                    return $fields;
                });
                if ($outcome === 'kept') {
                    try {
                        (new GalleryStorage($enginePath))->drop($media['media_id']);
                    } catch (\Throwable $error) {
                        \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'pipvision', 'kept capture picture not released: ' . get_class($error));
                    }
                }
                self::logInfo('portrait ' . $outcome . ': mode=npc_portrait perspective=' . $request['perspective'] . ' actor=' . ($subjectName !== '' ? $subjectName : $actorIdentityId) . ' record_id=' . $recordId);
                \Logger::phaseEnd('itt', ['capture_id' => $request['capture_id'], 'record_id' => $recordId]);
                return [200, true, $extra];
            }

            $portraitBytes = self::portraitJpeg($media['path'], $width, $height);
            synth_visual_validate_runtime($db, $request);
            $portraitMedia = synth_media_publish_bytes($enginePath, $portraitBytes, 'image/jpeg');
            synth_media_register($db, $portraitMedia, [
                'request_id' => $request['request_id'],
                'turn_id' => $request['turn_id'],
                'generation' => $request['generation'],
                'speaker_identity_id' => $actorIdentityId,
            ]);

            $portraitReference = [
                'schema' => 'synth.media.v1',
                'media_id' => $portraitMedia['media_id'],
                'content_type' => $portraitMedia['content_type'],
                'sha256' => $portraitMedia['sha256'],
                'size' => $portraitMedia['size'],
            ];
            $extra = [
                'record_id' => $recordId,
                'actor' => $subject,
                'portrait_media' => $portraitReference,
            ];
            self::complete($request, $recordId, 200, true, $extra, [], static function () use ($db, $actorIdentityId, $portraitMedia, $onlyIfMissing): void {
                try {
                    $saved = \Synth\Core\Entities\System\Npc::setCapturedPortrait(
                        $db,
                        (int) $actorIdentityId,
                        $portraitMedia['media_id'],
                        $onlyIfMissing
                    );
                } catch (\DomainException $error) {
                    throw new \SynthVisualRequestException(409, 'portrait_exists', $error->getMessage());
                }
                if (!$saved) {
                    throw new \RuntimeException('NPC portrait metadata update failed.');
                }
            });
            self::logInfo('portrait stored: mode=npc_portrait perspective=' . $request['perspective'] . ' actor=' . ($subjectName !== '' ? $subjectName : $actorIdentityId) . ' record_id=' . $recordId);
            \Logger::phaseEnd('itt', ['capture_id' => $request['capture_id'], 'record_id' => $recordId]);
            return [200, true, $extra];
        }

        $description = '';
        $provider = '';
        $model = '';
        if ($request['interaction_mode'] === \Synth\Managers\ActionsManager\UsePipVision::MODE) {
            // Use PipVision: the capture must name the NPC's issued, unclaimed action; it is claimed once, before the provider.
            \Synth\Managers\ActionsManager\UsePipVision::claimCapture($db, $request, (int) $actorIdentityId);
        }
        if ($placeDescribe) {
            // The place alone: no subject, no people and no reaction afterwards.
            $placeKey = VisionLooks::placeKey((string) $world['worldspace'], (string) $world['location']);
            self::logInfo('background place_describe triggered: place=' . $placeKey . ' capture_id=' . $request['capture_id']);
            try {
                $result = \Synth\Drivers\Llm\ModelSlot::during(\Synth\Drivers\Llm\ModelSlot::AMBIENT,
                    static fn () => VisionLooks::describe($media['path'], [
                        'worldspace' => $world['worldspace'],
                        'location' => $world['location'],
                        'instruction' => \Synth\Managers\PromptManager\PromptDefaults::effective('vision_place_background') . VisionLooks::PLACE_RULES,
                    ]));
            } catch (\Synth\Drivers\Llm\ModelBusy) {
                synth_visual_validate_runtime($db, $request);
                $extra = ['record_id' => $recordId, 'code' => 'model_busy'];
                self::complete($request, $recordId, 200, true, $extra);
                self::logInfo('background place_describe deferred: reason=model_busy place=' . $placeKey);
                \Logger::phaseEnd('itt', $extra);
                return [200, true, $extra];
            }
            synth_visual_validate_runtime($db, $request);
            // Guard against UNSEEN responses (CHIM 4 BackgroundVision parity) so UNSEEN is never stored as a place look.
            $unseen = VisionLooks::isUnseenResponse((string) ($result['description'] ?? ''));
            $description = $unseen ? '' : $result['description'];
            $provider = $result['provider'];
            $model = $result['model'];
            if ($unseen) {
                self::logInfo('background place_describe skipped: reason=place_unseen place=' . $placeKey);
            }
        } elseif ($npcDescribe || $npcView) {
            // The subject alone, through its own vision connector, with the gear the game saw it wear. No reaction afterwards.
            // A view picture is of what the subject sees, so it names no subject or gear.
            $name = $subjectName !== '' ? $subjectName : trim((string) $lookNpc['npc_name']);
            self::logInfo('background ' . $request['interaction_mode'] . ' triggered: subject=' . $name . ' capture_id=' . $request['capture_id']);
            $context = $npcView ? null : \Synth\Core\DbManager\Dao\RuntimeContextDao::current($db)
                ->payload($request['session_id'], $request['generation'], $request['context_sequence']);
            $worn = is_array($context) ? VisionLooks::worn($context, $subject) : '';
            try {
                $vision = \Synth\Core\Entities\System\Profile::visionOverride(\Synth\Core\Entities\System\Profile::npcMetadata($lookNpc));
            } catch (\InvalidArgumentException $error) {
                self::logInfo('background ' . $request['interaction_mode'] . ' refused: reason=no_vision_connector subject=' . $name);
                throw new \SynthVisualRequestException(409, 'no_vision_connector', $error->getMessage());
            }
            try {
                $result = \Synth\Drivers\Llm\ModelSlot::during(\Synth\Drivers\Llm\ModelSlot::AMBIENT,
                    static fn () => VisionLooks::describe($media['path'], [
                        'worldspace' => $world['worldspace'],
                        'location' => $world['location'],
                        'subject' => $npcView ? [] : ['name' => $name],
                        'worn' => $worn === '' ? [] : [$name => $worn],
                        'instruction' => strtr($npcView ? NpcView::INSTRUCTION : \Synth\Managers\PromptManager\PromptDefaults::effective('vision_npc_appearance')
                            . VisionLooks::NPC_RULES, ['{name}' => $name]),
                    ], $vision));
            } catch (\Synth\Drivers\Llm\ModelBusy) {
                synth_visual_validate_runtime($db, $request);
                $extra = ['record_id' => $recordId, 'code' => 'model_busy'];
                self::complete($request, $recordId, 200, true, $extra);
                self::logInfo('background ' . $request['interaction_mode'] . ' deferred: reason=model_busy subject=' . $name);
                \Logger::phaseEnd('itt', $extra);
                return [200, true, $extra];
            }
            synth_visual_validate_runtime($db, $request);
            // Not in the picture after all: the call still counts toward the limits, and no look is written.
            $unseen = VisionLooks::isUnseenResponse((string) ($result['description'] ?? ''));
            $description = $unseen ? '' : $result['description'];
            $provider = $result['provider'];
            $model = $result['model'];
            if ($unseen) {
                self::logInfo('background ' . $request['interaction_mode'] . ' skipped: reason=' . ($npcView ? 'view_unseen' : 'npc_unseen') . ' subject=' . $name);
            }
        } elseif (in_array($request['interaction_mode'], ['describe', \Synth\Managers\ActionsManager\UsePipVision::MODE], true)) {
            $connectorMetadata = [
                'worldspace' => $world['worldspace'],
                'location' => $world['location'],
                'subject' => ['name' => $subjectName],
                'nearby_actors' => array_values(array_filter(array_map(
                    static fn(array $identity): string => trim(strval($identity['display_name'] ?? '')),
                    $request['nearby_actors']
                ))),
            ];
            // The equipment the game observed on the people in the picture, so the description names it correctly.
            try {
                $context = isset($request['context_sequence'])
                    ? \Synth\Core\DbManager\Dao\RuntimeContextDao::current($db)->payload($request['session_id'], $request['generation'], $request['context_sequence'])
                    : null;
            } catch (\Throwable) {
                $context = null;
            }
            if ($context !== null) {
                foreach (array_slice(array_merge($subject !== [] ? [$subject] : [], $request['nearby_actors']), 0, 8) as $identity) {
                    $worn = VisionLooks::worn($context, $identity);
                    $name = trim(strval($identity['display_name'] ?? ''));
                    if ($worn !== '' && $name !== '') {
                        $connectorMetadata['worn'][$name] = $worn;
                    }
                }
            }
            // Only an identified subject can override the shared camera. Never reroute a missing explicit choice.
            $metadata = \Synth\Core\Entities\System\Profile::actorMetadata((int) $actorIdentityId, $db);
            try {
                $vision = \Synth\Core\Entities\System\Profile::visionOverride($metadata);
            } catch (\InvalidArgumentException $error) {
                throw new \SynthVisualRequestException(409, 'no_vision_connector', $error->getMessage());
            }
            $result = \Synth\Drivers\Llm\ModelSlot::during(\Synth\Drivers\Llm\ModelSlot::PLAYER,
                static fn () => VisionLooks::describe($media['path'], $connectorMetadata, $vision));
            synth_visual_validate_runtime($db, $request);
            $description = $result['description'];
            $provider = $result['provider'];
            $model = $result['model'];
        }
        $extra = ['record_id' => $recordId];
        if ($description !== '') {
            $extra += ['description' => $description, 'provider' => $provider, 'model' => $model];
        } elseif ($placeDescribe) {
            $extra['code'] = 'place_unseen';
        } elseif ($npcDescribe || $npcView) {
            $extra['code'] = $npcView ? 'view_unseen' : 'npc_unseen';
        }
        if ($request['interaction_mode'] === 'store_only') {
            synth_visual_validate_runtime($db, $request);
        }
        self::complete($request, $recordId, 200, true, $extra, [
            'description' => $description,
            'provider' => $provider,
            'model' => $model,
        ]);
        if ($npcDescribe) {
            if ($description !== '') {
                try {
                    VisionLooks::recordNpc((int) $lookNpc['id'], trim((string) $subject['playthrough_id']), $name, $description, $worn, $recordId);
                } catch (\Throwable $error) {
                    // The capture and its description are stored; only the look is missing.
                    \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'pipvision', 'NPC look not written: ' . get_class($error));
                }
            }
        } elseif ($npcView) {
            try {
                NpcView::record($subject, (string) $request['session_id'], (int) $request['generation'], (int) $world['game_time_ticks'], $description);
            } catch (\Throwable $error) {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'pipvision', 'NPC view not written: ' . get_class($error));
            }
        } elseif ($description !== '') {
            VisionLooks::recordPlace($world['worldspace'], $world['location'], $description, $recordId);
        }
        \Logger::phaseEnd('itt', [
            'capture_id' => $request['capture_id'],
            'record_id' => $recordId,
            'provider' => $provider,
            'model' => $model,
        ]);
        return [200, true, $extra];
    }

    /**
     * The centred 2:3 area of an image, scaled to 512x768 and encoded as JPEG at the PipVision image quality: an NPC
     * portrait. Used by the in-game portrait capture and the gallery's "Use as portrait".
     */
    public static function portraitJpeg(string $path, int $width, int $height): string
    {
        $rawImage = @file_get_contents($path);
        $source = is_string($rawImage) ? @imagecreatefromstring($rawImage) : false;
        if ($source === false) {
            throw new \SynthVisualRequestException(422, 'invalid_image', 'Published image could not be decoded.');
        }
        $targetWidth = 512;
        $targetHeight = 768;
        $targetRatio = $targetWidth / $targetHeight;
        $sourceRatio = $width / $height;
        $cropWidth = $sourceRatio > $targetRatio ? max(1, intval(round($height * $targetRatio))) : $width;
        $cropHeight = $sourceRatio > $targetRatio ? $height : max(1, intval(round($width / $targetRatio)));
        $portrait = imagecreatetruecolor($targetWidth, $targetHeight);
        if ($portrait === false || !imagecopyresampled(
            $portrait,
            $source,
            0,
            0,
            max(0, intval(($width - $cropWidth) / 2)),
            max(0, intval(($height - $cropHeight) / 2)),
            $targetWidth,
            $targetHeight,
            $cropWidth,
            $cropHeight
        )) {
            imagedestroy($source);
            if ($portrait !== false) {
                imagedestroy($portrait);
            }
            throw new \RuntimeException('NPC portrait crop failed.');
        }
        ob_start();
        $encoded = imagejpeg($portrait, null, max(45, min(synthGetGeneralSettingInt('PIPVISION_IMAGE_QUALITY', 88), 95)));
        $portraitBytes = ob_get_clean();
        imagedestroy($source);
        imagedestroy($portrait);
        if (!$encoded || !is_string($portraitBytes) || $portraitBytes === '') {
            throw new \RuntimeException('NPC portrait encoding failed.');
        }

        return $portraitBytes;
    }

    /**
     * The stored answer of a capture already claimed by an identical request, marked as replayed. A different
     * request under the same capture id, or one still in progress, is refused.
     *
     * @return array{0: int, 1: bool, 2: array}
     */
    private static function replay(array $existing, string $requestHash): array
    {
        if (!hash_equals(strval($existing['request_sha256'] ?? ''), $requestHash)) {
            throw new \SynthVisualRequestException(409, 'duplicate_conflict', 'Capture ID was already used for another request.');
        }
        $stored = self::storedResponse($existing);
        if ($stored === null) {
            throw new \SynthVisualRequestException(409, 'request_in_progress', 'This visual request is already being processed.', true);
        }
        return [intval($stored['http_status']), boolval($stored['ok']), array_merge(
            is_array($stored['extra']) ? $stored['extra'] : [],
            ['replayed' => true]
        )];
    }

    /**
     * Best effort: removes the frame the game just uploaded for a background place look that needed no description. Only
     * a fresh, unclaimed image matching the request's reference goes; anything the registry or an NPC portrait refers to
     * stays. A failure leaves the file, as before.
     */
    private static function dropPlaceUpload(string $enginePath, object $db, array $reference): void
    {
        try {
            $media = synth_media_resolve($enginePath, strval($reference['media_id'] ?? ''), ['image/jpeg', 'image/png', 'image/webp']);
            if (!hash_equals($media['sha256'], strval($reference['sha256'] ?? ''))
                || $media['content_type'] !== ($reference['content_type'] ?? null) || $media['size'] !== ($reference['size'] ?? null)) {
                return;
            }
            if (\Synth\Core\DbManager\Dao\MediaObjectDao::current($db)->dropUnclaimedImage(strval($media['media_id']))) {
                @unlink($media['path']);
                @unlink($media['path'] . '.json');
            }
        } catch (\Throwable) {
        }
    }

    private static function storedResponse(array $row): ?array
    {
        $payload = $row['response_payload'] ?? null;
        if (is_string($payload)) {
            $payload = json_decode($payload, true);
        }
        return is_array($payload) && isset($payload['http_status'], $payload['ok'], $payload['extra'])
            ? $payload : null;
    }

    private static function complete(array $request, int $recordId, int $status, bool $ok, array $extra, array $fields = [], ?callable $persistPortrait = null): void
    {
        $fields['response_payload'] = [
            'http_status' => $status,
            'ok' => $ok,
            'extra' => $extra,
        ];
        synthVisualContextCompleteOwned($request, $recordId, $fields, $persistPortrait);
    }

    /** Resolve an existing media/<sha256> portrait using the same delivery check as media.php (valid file AND ready row). */
    private static function portraitMediaReference(string $enginePath, object $db, string $mediaId): ?array
    {
        if (preg_match('#^media/[a-f0-9]{64}$#D', $mediaId) !== 1) {
            return null;
        }
        try {
            $resolved = synth_media_resolve($enginePath, $mediaId, ['image/jpeg', 'image/png', 'image/webp']);
            synth_media_require_ready($db, $resolved);
            return [
                'schema' => 'synth.media.v1',
                'media_id' => $resolved['media_id'],
                'content_type' => $resolved['content_type'],
                'sha256' => $resolved['sha256'],
                'size' => $resolved['size'],
            ];
        } catch (\Throwable $error) {
            self::logInfo('kept portrait media is not deliverable: ' . get_class($error));
            return null;
        }
    }

    /** Concise operational diagnostics for background vision and portrait captures; never throws. */
    private static function logInfo(string $message): void
    {
        try {
            if (class_exists(\Logger::class)) {
                \Logger::info('[pipvision] ' . $message);
            } elseif (class_exists(\Synth\Lib\Logger::class)) {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'pipvision', $message);
            }
        } catch (\Throwable) {
        }
    }
}
