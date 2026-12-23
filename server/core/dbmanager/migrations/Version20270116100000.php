<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270116100000 extends AbstractMigration
{
    /** Music connector presets, playthrough-owned song recordings, and PerformSong core action. */
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_music_connector (
                id serial PRIMARY KEY,
                label text NOT NULL,
                driver text NOT NULL,
                model text NOT NULL,
                url text,
                duration integer,
                style text NOT NULL,
                conversion text NOT NULL DEFAULT 'off'
            )
            SQL);

        $style = 'warm acoustic jazz lounge ballad, live Commonwealth stage vocals, soft guitar and piano, intimate room acoustics';
        $presets = [
            ['ElevenLabs Music', 'eleven', 'music_v2_5', 'NULL', '30', $style, 'off'],
            ['Suno', 'suno', 'V6', 'NULL', '30', $style, 'off'],
            ['MiniMax Music', 'minimax', 'v2.6', 'NULL', 'NULL', $style, 'off'],
            ['ACE-Step', 'ace', 'server-default', "'http://127.0.0.1:8026'", '30', $style, 'off'],
        ];
        foreach ($presets as [$label, $driver, $model, $urlSql, $durationSql, $presetStyle, $conversion]) {
            $this->addSql(<<<SQL
                INSERT INTO public.core_music_connector (label, driver, model, url, duration, style, conversion)
                SELECT '{$label}', '{$driver}', '{$model}', {$urlSql}, {$durationSql}, '{$presetStyle}', '{$conversion}'
                WHERE NOT EXISTS (
                    SELECT 1 FROM public.core_music_connector WHERE driver = '{$driver}'
                )
                SQL);
        }

        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_song (
                id serial PRIMARY KEY,
                playthrough_id text NOT NULL,
                character_id integer NOT NULL,
                performer text NOT NULL,
                title text NOT NULL,
                lyrics text NOT NULL,
                location text NOT NULL,
                provider text NOT NULL,
                model text NOT NULL,
                voice text NOT NULL,
                recording_key text NOT NULL,
                repertoire text NOT NULL,
                duration_ms integer NOT NULL,
                favourite boolean NOT NULL DEFAULT false,
                created_at timestamptz NOT NULL DEFAULT now(),
                last_requested_at timestamptz NOT NULL DEFAULT now(),
                audio bytea NOT NULL CHECK (octet_length(audio) >= 144000 AND octet_length(audio) <= 9000000),
                gamets bigint
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE INDEX IF NOT EXISTS core_song_repertoire_key_idx
                ON public.core_song (repertoire, recording_key)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IF NOT EXISTS core_song_repertoire_recent_idx
                ON public.core_song (repertoire, last_requested_at DESC, id DESC)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IF NOT EXISTS core_song_playthrough_idx
                ON public.core_song (playthrough_id, id DESC)
            SQL);

        $this->addSql(<<<'SQL'
            INSERT INTO public.core_action (
                code_name,
                action_name,
                description,
                return_message,
                available_to_npc,
                available_to_followers,
                available_to_narrator,
                is_activated,
                parameters_json,
                metadata,
                game_function,
                import_version,
                script_proxy_program
            ) VALUES (
                'PerformSong',
                'PerformSong',
                'Perform a sung song now when asked for a song. Introduce its subject in one short spoken sentence using relevant public details you know. Do not write the lyrics, just indicate your intention to sing. Never select this for talk about music or a future performance.',
                '#SYNTH_NAME# performs a song.',
                TRUE,
                TRUE,
                FALSE,
                TRUE,
                '{"type":"object","required":[],"properties":{},"additionalProperties":false}'::jsonb,
                '{"source":"functions.php","status":"active","builtin":true,"dispatch":"server_action"}'::jsonb,
                FALSE,
                0,
                NULL
            )
            ON CONFLICT (code_name) DO UPDATE SET
                action_name = EXCLUDED.action_name,
                description = EXCLUDED.description,
                return_message = EXCLUDED.return_message,
                available_to_npc = EXCLUDED.available_to_npc,
                available_to_followers = EXCLUDED.available_to_followers,
                available_to_narrator = EXCLUDED.available_to_narrator,
                is_activated = EXCLUDED.is_activated,
                parameters_json = EXCLUDED.parameters_json,
                metadata = EXCLUDED.metadata,
                game_function = EXCLUDED.game_function,
                import_version = EXCLUDED.import_version,
                script_proxy_program = EXCLUDED.script_proxy_program,
                updated_at = NOW()
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM public.core_action_custom WHERE code_name = 'PerformSong'");
        $this->addSql(<<<'SQL'
            DO $$
            DECLARE
                deleted_id integer;
                seq_name text := pg_get_serial_sequence('public.core_action', 'id');
            BEGIN
                DELETE FROM public.core_action WHERE code_name = 'PerformSong' RETURNING id INTO deleted_id;
                IF deleted_id IS NOT NULL AND seq_name IS NOT NULL AND deleted_id > 1 THEN
                    PERFORM setval(seq_name, deleted_id - 1, true)
                    WHERE (SELECT last_value FROM public.core_action_id_seq) = deleted_id;
                END IF;
            END
            $$
            SQL);
        $this->addSql('DROP TABLE IF EXISTS public.core_song');
        $this->addSql('DROP TABLE IF EXISTS public.core_music_connector');
    }
}
