<?php

declare(strict_types=1);

namespace Synth\Tests\Narrator;

use DomainException;
use InvalidArgumentException;
use Synth\Core\DbManager\Database;
use Synth\Core\DbManager\Dao\PlaythroughDeleteDao;
use Synth\Core\DbManager\Dao\PlaythroughProfileDao;
use Synth\Core\Entities\System\NarratorDynamicProfile as NarratorDynamicProfileEntity;
use Synth\Managers\Narrator\NarratorBehaviour;
use Synth\Managers\Narrator\NarratorDynamicProfile;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

final class NarratorDynamicProfileTest extends \DatabaseTestCase
{
    private const DEF_ID = 'nd-11112222333344445555666677778888';

    public function testValidateFieldsAcceptsValidAndRejectsInvalid(): void
    {
        self::assertSame([], NarratorDynamicProfile::validateFields([]));
        self::assertSame(['personality', 'style', 'goals'], NarratorDynamicProfile::validateFields(['personality', 'style', 'goals']));

        try {
            NarratorDynamicProfile::validateFields(['personality', 'personality']);
            self::fail('Duplicate field should throw');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            NarratorDynamicProfile::validateFields(['background']);
            self::fail('Unsupported field should throw');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testParseResponseEnforcesExactKeysAndLimits(): void
    {
        $parsed = NarratorDynamicProfile::parseResponse(
            json_encode(['personality' => 'Weathered Commonwealth observer.', 'goals' => 'Keep the Sole Survivor alive.'], JSON_THROW_ON_ERROR),
            ['personality', 'goals']
        );
        self::assertSame([
            'personality' => 'Weathered Commonwealth observer.',
            'goals' => 'Keep the Sole Survivor alive.',
        ], $parsed);

        // Missing key, extra key, blank text, and over-limit text must all be rejected.
        self::assertNull(NarratorDynamicProfile::parseResponse('{"personality":"Only one"}', ['personality', 'goals']));
        self::assertNull(NarratorDynamicProfile::parseResponse('{"personality":"One","extra":"Two"}', ['personality']));
        self::assertNull(NarratorDynamicProfile::parseResponse('{"personality":"   "}', ['personality']));
        self::assertNull(NarratorDynamicProfile::parseResponse(json_encode(['goals' => str_repeat('a', 1001)], JSON_THROW_ON_ERROR), ['goals']));
    }

    public function testConnectorResolutionFallsBackFromProfilesToLarge(): void
    {
        self::assertSame(42, NarratorDynamicProfile::resolveConnectorId([
            'CORE_CONNECTOR_PROFILES' => '42',
            'CORE_CONNECTOR_LARGE' => '99',
        ]));
        self::assertSame(99, NarratorDynamicProfile::resolveConnectorId([
            'CORE_CONNECTOR_PROFILES' => '',
            'CORE_CONNECTOR_LARGE' => '99',
        ]));
    }

    public function testStateLineageRevisionResetAndConsentEnforcement(): void
    {
        $db = new \sql();
        \Synth\Bootstrap::set('db', $db);
        Database::boot($db);
        $conn = Database::getEntityManager()->getConnection();

        $playthrough = 'pt-dyn-' . bin2hex(random_bytes(4));
        $session = 'sess-dyn-' . bin2hex(random_bytes(4));

        // Seed definition + two authored revisions.
        $conn->executeStatement("INSERT INTO public.core_narrator_definition (definition_id, scope) VALUES (?, 'narrator')", [self::DEF_ID]);
        $rev1 = (int) $conn->fetchOne(
            "INSERT INTO public.core_narrator_definition_revision
                (definition_id, prior_revision_id, name, personality, background, style, voice, behaviour)
             VALUES (?, NULL, 'Codsworth Voice', 'Authored personality', 'Pre-war butler', 'Authored style', 'male_butler', ?)
             RETURNING revision_id",
            [self::DEF_ID, json_encode(['goals' => 'Authored goal'], JSON_THROW_ON_ERROR)]
        );
        $rev2 = (int) $conn->fetchOne(
            "INSERT INTO public.core_narrator_definition_revision
                (definition_id, prior_revision_id, name, personality, background, style, voice, behaviour)
             VALUES (?, ?, 'Codsworth Voice', 'Revised personality', 'Pre-war butler', 'Revised style', 'male_butler', ?)
             RETURNING revision_id",
            [self::DEF_ID, $rev1, json_encode(['goals' => 'Revised goal'], JSON_THROW_ON_ERROR)]
        );

        // Seed a branching state tree: state1 -> state2 -> state3, plus branch state1 -> stateBranch.
        $applied1 = json_encode([self::DEF_ID => $rev1], JSON_THROW_ON_ERROR);
        $state1 = (int) $conn->fetchOne(
            "INSERT INTO public.core_narrator_state
                (parent_state_id, playthrough_id, applied_revisions, selected_definition_id, cause, session_id, generation, request_id)
             VALUES (NULL, ?, CAST(? AS jsonb), ?, 'select', ?, 1, 'req-1') RETURNING state_id",
            [$playthrough, $applied1, self::DEF_ID, $session]
        );
        $state2 = (int) $conn->fetchOne(
            "INSERT INTO public.core_narrator_state
                (parent_state_id, playthrough_id, applied_revisions, selected_definition_id, cause, session_id, generation, request_id)
             VALUES (?, ?, CAST(? AS jsonb), ?, 'input', ?, 1, 'req-2') RETURNING state_id",
            [$state1, $playthrough, $applied1, self::DEF_ID, $session]
        );
        $state3 = (int) $conn->fetchOne(
            "INSERT INTO public.core_narrator_state
                (parent_state_id, playthrough_id, applied_revisions, selected_definition_id, cause, session_id, generation, request_id)
             VALUES (?, ?, CAST(? AS jsonb), ?, 'reply', ?, 1, 'req-3') RETURNING state_id",
            [$state2, $playthrough, $applied1, self::DEF_ID, $session]
        );
        $stateBranch = (int) $conn->fetchOne(
            "INSERT INTO public.core_narrator_state
                (parent_state_id, playthrough_id, applied_revisions, selected_definition_id, cause, session_id, generation, request_id)
             VALUES (?, ?, CAST(? AS jsonb), ?, 'input', ?, 1, 'req-branch') RETURNING state_id",
            [$state1, $playthrough, $applied1, self::DEF_ID, $session]
        );

        // Seed a witnessed Wasteland event (64-bit gamets).
        $conn->executeStatement(
            "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts, people, location, party, delivery_state)
             VALUES ('chat', 'Preston Garvey: Another settlement needs your help in Sanctuary.', ?, CAST(? AS bigint), ?, ?, 'Preston Garvey', 'Sanctuary Hills', '', 'emitted')",
            [$playthrough, '5000000000', time(), time()]
        );

        $revisionRow1 = [
            'definition_id' => self::DEF_ID,
            'revision_id' => $rev1,
            'name' => 'Codsworth Voice',
            'personality' => 'Authored personality',
            'background' => 'Pre-war butler',
            'style' => 'Authored style',
            'behaviour' => json_encode(['goals' => 'Authored goal'], JSON_THROW_ON_ERROR),
        ];

        // Starts disabled by default -> update refuses with 'disabled'.
        $disabled = NarratorDynamicProfile::update($playthrough, $state2, $revisionRow1, static fn () => '{}', $db);
        self::assertFalse($disabled['ok']);
        self::assertSame('disabled', $disabled['reason']);

        // Enable personality + goals (leaving style disabled), verify optimistic revision check.
        $saved = NarratorDynamicProfileEntity::saveSetting($playthrough, self::DEF_ID, true, ['personality', 'goals'], 0, $db);
        self::assertTrue($saved['enabled']);
        self::assertSame(1, $saved['revision']);
        try {
            NarratorDynamicProfileEntity::saveSetting($playthrough, self::DEF_ID, false, [], 0, $db);
            self::fail('Stale revision should throw DomainException');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        // Run manual update on state2 with stubbed Fallout 4 model response.
        $capturedMessages = null;
        $updated = NarratorDynamicProfile::update(
            $playthrough,
            $state2,
            $revisionRow1,
            static function (array $connector, array $messages) use (&$capturedMessages): string {
                $capturedMessages = $messages;
                return json_encode([
                    'personality' => 'Protective of Sanctuary settlers.',
                    'goals' => 'Guide the Sole Survivor to help Preston.',
                ], JSON_THROW_ON_ERROR);
            },
            $db
        );
        self::assertTrue($updated['ok']);
        self::assertStringContainsString('Fallout 4', $capturedMessages[0]['content']);
        self::assertStringContainsString('Wasteland', $capturedMessages[0]['content']);

        // Authored revision in DB is untouched.
        $dbRev = $conn->fetchAssociative('SELECT personality, style FROM public.core_narrator_definition_revision WHERE revision_id = ?', [$rev1]);
        self::assertSame('Authored personality', $dbRev['personality']);
        self::assertSame('Authored style', $dbRev['style']);

        // Descendant state3 inherits state2's dynamic profile, overlaying ONLY enabled fields.
        $appliedOnState3 = NarratorDynamicProfile::apply($playthrough, $state3, $revisionRow1, $db);
        self::assertSame('Protective of Sanctuary settlers.', $appliedOnState3['personality']);
        self::assertSame('Authored style', $appliedOnState3['style']);
        self::assertSame('Guide the Sole Survivor to help Preston.', NarratorBehaviour::of($appliedOnState3)['goals']);

        // values() must ALSO enforce consent and field filters so disabled/unchecked fields never leak to narrator_state.
        $valuesEnabled = NarratorDynamicProfile::values($playthrough, $state3, self::DEF_ID, $rev1, $db);
        self::assertSame(['personality', 'goals'], array_keys($valuesEnabled));
        NarratorDynamicProfileEntity::saveSetting($playthrough, self::DEF_ID, true, ['personality'], 1, $db);
        $valuesPersonalityOnly = NarratorDynamicProfile::values($playthrough, $state3, self::DEF_ID, $rev1, $db);
        self::assertSame(['personality'], array_keys($valuesPersonalityOnly));
        NarratorDynamicProfileEntity::saveSetting($playthrough, self::DEF_ID, false, ['personality'], 2, $db);
        self::assertSame([], NarratorDynamicProfile::values($playthrough, $state3, self::DEF_ID, $rev1, $db));
        NarratorDynamicProfileEntity::saveSetting($playthrough, self::DEF_ID, true, ['personality', 'goals'], 3, $db);

        // Reloading earlier branch stateBranch (parent = state1) does NOT see state2's update.
        $appliedOnBranch = NarratorDynamicProfile::apply($playthrough, $stateBranch, $revisionRow1, $db);
        self::assertSame('Authored personality', $appliedOnBranch['personality']);
        self::assertSame('Authored goal', NarratorBehaviour::of($appliedOnBranch)['goals']);

        // Applying a new authored revision ($rev2) starts fresh from authored text.
        $revisionRow2 = ['revision_id' => $rev2, 'personality' => 'Revised personality', 'style' => 'Revised style',
            'behaviour' => json_encode(['goals' => 'Revised goal'], JSON_THROW_ON_ERROR)] + $revisionRow1;
        $appliedRev2 = NarratorDynamicProfile::apply($playthrough, $state3, $revisionRow2, $db);
        self::assertSame('Revised personality', $appliedRev2['personality']);
        self::assertSame('Revised goal', NarratorBehaviour::of($appliedRev2)['goals']);

        // PlaythroughDeleteDao sweeps dynamic profile tables cleanly while keeping global narrator definition.
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version, active_generation, capabilities, state)
             VALUES (?, ?, 'fo4', 'flat', '1.0', '1.0', 1, '[]'::jsonb, 'halted')",
            [$session, $playthrough]
        );
        $directConn = \Doctrine\DBAL\DriverManager::getConnection([
            'driver' => 'pgsql',
            'host' => synthTestDatabaseSettings()['host'],
            'port' => (int) synthTestDatabaseSettings()['port'],
            'dbname' => synthTestDatabaseName(),
            'user' => synthTestDatabaseSettings()['user'],
            'password' => synthTestDatabaseSettings()['password'],
        ]);
        try {
            $emConfig = new \Doctrine\ORM\Configuration();
            $emConfig->setMetadataDriverImpl(new \Doctrine\ORM\Mapping\Driver\AttributeDriver([dirname(__DIR__, 2) . '/core/entities/base']));
            $emConfig->enableNativeLazyObjects(true);
            $directEm = new \Doctrine\ORM\EntityManager($directConn, $emConfig);
            $impact = PlaythroughProfileDao::using($directEm)->inactiveImpact($playthrough, '');
            self::assertNotNull($impact);
            $deleted = PlaythroughDeleteDao::using($directEm)->delete($playthrough, $impact['digest']);
        } finally {
            $directConn->close();
        }
        self::assertArrayHasKey('deleted_rows_by_table', $deleted);
        self::assertSame(1, $deleted['deleted_rows_by_table']['core_narrator_dynamic_setting']);
        self::assertSame(1, $deleted['deleted_rows_by_table']['core_narrator_dynamic_profile']);
        self::assertNotFalse($conn->fetchOne('SELECT 1 FROM public.core_narrator_definition WHERE definition_id = ?', [self::DEF_ID]));
    }
}
