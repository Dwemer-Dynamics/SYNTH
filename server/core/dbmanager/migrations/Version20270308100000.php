<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270308100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove the learned relationship tables, runtime columns, history check value, and retired config keys';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DELETE FROM public.core_worker_job WHERE job_type = \'relationship\'');
        $this->addSql('ALTER TABLE public.core_worker_job DROP CONSTRAINT IF EXISTS worker_jobs_relationship_evaluation_id_fkey');
        $this->addSql('ALTER TABLE public.core_worker_job DROP CONSTRAINT IF EXISTS worker_jobs_relationship_interaction_id_fkey');
        $this->addSql('DROP INDEX IF EXISTS public.worker_jobs_active_relationship_evaluation');
        $this->addSql('DROP INDEX IF EXISTS public.worker_jobs_relationship_interaction');
        $this->addSql('ALTER TABLE public.core_worker_job DROP CONSTRAINT IF EXISTS worker_jobs_check');
        $this->addSql('ALTER TABLE public.core_worker_job DROP CONSTRAINT IF EXISTS worker_jobs_job_type_check');
        $this->addSql('ALTER TABLE public.core_worker_job DROP COLUMN IF EXISTS relationship_evaluation_id, DROP COLUMN IF EXISTS relationship_interaction_id');
        $this->addSql('ALTER TABLE public.core_worker_job ADD CONSTRAINT worker_jobs_job_type_check CHECK ((job_type = ANY (ARRAY[\'memory\'::text, \'profile\'::text, \'diary\'::text, \'tts\'::text, \'middleterm\'::text])))');
        $this->addSql('DROP TABLE IF EXISTS public.core_relationship_revision_source');
        $this->addSql('DROP TABLE IF EXISTS public.core_relationship_result_prior');
        $this->addSql('DROP TABLE IF EXISTS public.core_relationship_interaction_result_prior');
        $this->addSql('DROP TABLE IF EXISTS public.core_relationship_interaction_prior');
        $this->addSql('DROP TABLE IF EXISTS public.core_relationship_evaluation_source');
        $this->addSql('DROP TABLE IF EXISTS public.core_relationship_response_source');
        $this->addSql('DROP TABLE IF EXISTS public.core_relationship_revision');
        $this->addSql('DROP TABLE IF EXISTS public.core_relationship_result');
        $this->addSql('DROP TABLE IF EXISTS public.core_relationship_interaction_result');
        $this->addSql('DROP TABLE IF EXISTS public.core_relationship_evaluation');
        $this->addSql('DROP TABLE IF EXISTS public.core_relationship_interaction_evaluation');
        $this->addSql('DROP TABLE IF EXISTS public.core_relationship_response_input');
        $this->addSql('DROP TABLE IF EXISTS public.core_relationship_actor_control_event');
        $this->addSql('DROP TABLE IF EXISTS public.core_relationship_actor_control');
        $this->addSql('DROP TABLE IF EXISTS public.core_relationship_eval_queue');
        $this->addSql('DROP TABLE IF EXISTS public.core_relationship_init_queue');
        $this->addSql('DROP SEQUENCE IF EXISTS public.relationship_eval_queue_id_seq');
        $this->addSql('DROP SEQUENCE IF EXISTS public.relationship_init_queue_id_seq');
        $this->addSql('DROP SEQUENCE IF EXISTS public.relationship_evaluations_id_seq');
        $this->addSql('DROP SEQUENCE IF EXISTS public.relationship_interaction_evaluations_id_seq');
        $this->addSql('ALTER TABLE public.core_runtime_session DROP COLUMN IF EXISTS relationship_dispatch_after');
        $this->addSql('ALTER TABLE public.core_worldknowledge_gameplay_state DROP CONSTRAINT IF EXISTS core_worldknowledge_gameplay_state_cursor');
        $this->addSql('ALTER TABLE public.core_worldknowledge_gameplay_state DROP COLUMN IF EXISTS last_relationship_change_id');
        $this->addSql('ALTER TABLE public.core_worldknowledge_gameplay_state ADD CONSTRAINT core_worldknowledge_gameplay_state_cursor CHECK (((last_event_id >= 0) AND (last_milestone_id >= 0)))');
        $this->addSql('DELETE FROM public.core_history_event WHERE request_id IS NULL AND (event_payload ->> \'type\') = \'relationship_manual\'');
        $this->addSql('ALTER TABLE public.core_history_event DROP CONSTRAINT IF EXISTS history_request_or_manual');
        $this->addSql('ALTER TABLE public.core_history_event ADD CONSTRAINT history_request_or_manual CHECK (((request_id IS NOT NULL) OR ((COALESCE((event_payload ->> \'type\'::text), \'\'::text) = ANY (ARRAY[\'visual_manual\'::text, \'diary_control\'::text, \'middleterm_control\'::text, \'middleterm_regeneration\'::text, \'npc_editor\'::text, \'script_event\'::text])) AND (NOT ((event_payload ->> \'delivery_state\'::text) IS DISTINCT FROM \'derived\'::text)))))');
        $this->addSql('DELETE FROM public.core_config_setting WHERE scope = \'general\' AND config_key IN (\'RELATIONSHIP_SYSTEM_ENABLED\', \'RELLLM_CONNECTOR\', \'RELATIONSHIPS_UPDATE_CHANCE\', \'NEVER_CLEAR_RELATIONSHIP_DATA\', \'WORLDKNOWLEDGE_GAMEPLAY_KNOWS_RELATIONSHIP_AFFINITY\')');
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_relationship_eval_queue (
                id integer NOT NULL,
                npc_id integer NOT NULL,
                eval_data jsonb NOT NULL,
                created_at timestamp without time zone DEFAULT now(),
                retry_count integer DEFAULT 0,
                last_error text
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE SEQUENCE public.relationship_eval_queue_id_seq
                AS integer
                START WITH 1
                INCREMENT BY 1
                NO MINVALUE
                NO MAXVALUE
                CACHE 1
            SQL);
        $this->addSql('ALTER SEQUENCE public.relationship_eval_queue_id_seq OWNED BY public.core_relationship_eval_queue.id');
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_relationship_init_queue (
                id integer NOT NULL,
                npc_id integer NOT NULL,
                init_data jsonb NOT NULL,
                created_at timestamp without time zone DEFAULT now(),
                retry_count integer DEFAULT 0,
                last_error text
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE SEQUENCE public.relationship_init_queue_id_seq
                AS integer
                START WITH 1
                INCREMENT BY 1
                NO MINVALUE
                NO MAXVALUE
                CACHE 1
            SQL);
        $this->addSql('ALTER SEQUENCE public.relationship_init_queue_id_seq OWNED BY public.core_relationship_init_queue.id');
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_relationship_actor_control_event (
                actor_identity_id bigint NOT NULL,
                revision bigint NOT NULL,
                locked boolean NOT NULL,
                barrier_event_id bigint NOT NULL,
                session_id text NOT NULL,
                generation bigint NOT NULL,
                context_sequence bigint NOT NULL,
                changed_at timestamp with time zone DEFAULT clock_timestamp() NOT NULL,
                legacy_profile_id bigint,
                CONSTRAINT relationship_actor_control_events_barrier_event_id_check CHECK ((barrier_event_id > 0)),
                CONSTRAINT relationship_actor_control_events_legacy_profile_id_check CHECK ((legacy_profile_id > 0)),
                CONSTRAINT relationship_actor_control_events_revision_check CHECK ((revision > 0))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_relationship_actor_control (
                actor_identity_id bigint NOT NULL,
                locked boolean NOT NULL,
                revision bigint NOT NULL,
                barrier_event_id bigint NOT NULL,
                changed_at timestamp with time zone DEFAULT clock_timestamp() NOT NULL,
                CONSTRAINT relationship_actor_controls_barrier_event_id_check CHECK ((barrier_event_id > 0)),
                CONSTRAINT relationship_actor_controls_revision_check CHECK ((revision > 0))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_relationship_evaluation_source (
                evaluation_id bigint NOT NULL,
                history_event_id bigint NOT NULL
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_relationship_evaluation (
                id bigint NOT NULL,
                actor_identity_id bigint NOT NULL,
                response_history_event_id bigint NOT NULL,
                session_id text NOT NULL,
                request_id text NOT NULL,
                generation bigint NOT NULL,
                context_sequence bigint NOT NULL,
                input_payload jsonb NOT NULL,
                input_sha256 character(64) NOT NULL,
                created_at timestamp with time zone DEFAULT now() NOT NULL,
                CONSTRAINT relationship_evaluations_input_payload_check CHECK ((jsonb_typeof(input_payload) = 'object'::text)),
                CONSTRAINT relationship_evaluations_input_sha256_check CHECK ((input_sha256 ~ '^[0-9a-f]{64}$'::text))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE SEQUENCE public.relationship_evaluations_id_seq
                START WITH 1
                INCREMENT BY 1
                NO MINVALUE
                NO MAXVALUE
                CACHE 1
            SQL);
        $this->addSql('ALTER SEQUENCE public.relationship_evaluations_id_seq OWNED BY public.core_relationship_evaluation.id');
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_relationship_interaction_evaluation (
                id bigint NOT NULL,
                speaker_identity_id bigint NOT NULL,
                listener_identity_id bigint NOT NULL,
                response_history_event_id bigint NOT NULL,
                session_id text NOT NULL,
                request_id text NOT NULL,
                generation bigint NOT NULL,
                context_sequence bigint NOT NULL,
                input_payload jsonb NOT NULL,
                input_sha256 character(64) NOT NULL,
                created_at timestamp with time zone DEFAULT clock_timestamp() NOT NULL,
                CONSTRAINT relationship_interaction_evaluations_check CHECK ((speaker_identity_id <> listener_identity_id)),
                CONSTRAINT relationship_interaction_evaluations_input_payload_check CHECK ((jsonb_typeof(input_payload) = 'object'::text)),
                CONSTRAINT relationship_interaction_evaluations_input_sha256_check CHECK ((input_sha256 ~ '^[0-9a-f]{64}$'::text))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE SEQUENCE public.relationship_interaction_evaluations_id_seq
                START WITH 1
                INCREMENT BY 1
                NO MINVALUE
                NO MAXVALUE
                CACHE 1
            SQL);
        $this->addSql('ALTER SEQUENCE public.relationship_interaction_evaluations_id_seq OWNED BY public.core_relationship_interaction_evaluation.id');
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_relationship_interaction_prior (
                interaction_id bigint NOT NULL,
                actor_identity_id bigint NOT NULL,
                prior_history_event_id bigint NOT NULL
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_relationship_interaction_result_prior (
                result_history_event_id bigint NOT NULL,
                actor_identity_id bigint NOT NULL,
                prior_history_event_id bigint NOT NULL,
                CONSTRAINT relationship_interaction_result_priors_check CHECK ((prior_history_event_id < result_history_event_id))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_relationship_interaction_result (
                history_event_id bigint NOT NULL,
                interaction_id bigint NOT NULL,
                job_id bigint NOT NULL,
                result_payload jsonb NOT NULL,
                CONSTRAINT relationship_interaction_results_result_payload_check CHECK ((jsonb_typeof(result_payload) = 'object'::text))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_relationship_response_input (
                history_event_id bigint NOT NULL,
                session_id text NOT NULL,
                request_id text NOT NULL,
                actor_identity_id bigint NOT NULL,
                response_sha256 character(64) NOT NULL,
                response_payload jsonb NOT NULL,
                CONSTRAINT relationship_response_inputs_response_payload_check CHECK ((jsonb_typeof(response_payload) = 'object'::text)),
                CONSTRAINT relationship_response_inputs_response_sha256_check CHECK ((response_sha256 ~ '^[0-9a-f]{64}$'::text))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_relationship_response_source (
                response_history_event_id bigint NOT NULL,
                source_history_event_id bigint NOT NULL,
                CONSTRAINT relationship_response_sources_check CHECK ((source_history_event_id < response_history_event_id))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_relationship_result_prior (
                result_history_event_id bigint NOT NULL,
                prior_history_event_id bigint NOT NULL,
                CONSTRAINT relationship_result_priors_check CHECK ((prior_history_event_id < result_history_event_id))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_relationship_result (
                history_event_id bigint NOT NULL,
                evaluation_id bigint NOT NULL,
                job_id bigint NOT NULL,
                result_payload jsonb NOT NULL,
                CONSTRAINT relationship_results_result_payload_check CHECK ((jsonb_typeof(result_payload) = 'object'::text))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_relationship_revision_source (
                relationship_history_event_id bigint NOT NULL,
                source_history_event_id bigint NOT NULL,
                CONSTRAINT relationship_revision_sources_check CHECK ((source_history_event_id < relationship_history_event_id))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_relationship_revision (
                history_event_id bigint NOT NULL,
                actor_identity_id bigint NOT NULL,
                subject_identity_id bigint NOT NULL,
                prior_history_event_id bigint,
                affinity integer,
                relationship_type text,
                input_payload jsonb NOT NULL,
                input_hash character(64) NOT NULL,
                result_history_event_id bigint,
                details jsonb DEFAULT '{}'::jsonb NOT NULL,
                interaction_result_history_event_id bigint,
                CONSTRAINT relationship_known_or_reset CHECK ((((affinity IS NOT NULL) AND (relationship_type IS NOT NULL)) OR ((affinity IS NULL) AND (relationship_type IS NULL) AND (details = '{}'::jsonb) AND (prior_history_event_id IS NULL) AND (result_history_event_id IS NULL) AND (interaction_result_history_event_id IS NULL) AND (NOT ((input_payload ->> 'schema'::text) IS DISTINCT FROM 'synth.relationship.manual.v2'::text)) AND (NOT ((input_payload -> 'state'::text) IS DISTINCT FROM 'null'::jsonb))))),
                CONSTRAINT relationship_revisions_affinity_check CHECK (((affinity >= '-100'::integer) AND (affinity <= 100))),
                CONSTRAINT relationship_revisions_check CHECK ((actor_identity_id <> subject_identity_id)),
                CONSTRAINT relationship_revisions_check1 CHECK ((prior_history_event_id < history_event_id)),
                CONSTRAINT relationship_revisions_check2 CHECK (((interaction_result_history_event_id IS NULL) OR (result_history_event_id IS NULL))),
                CONSTRAINT relationship_revisions_details_check CHECK ((jsonb_typeof(details) = 'object'::text)),
                CONSTRAINT relationship_revisions_input_hash_check CHECK ((input_hash ~ '^[0-9a-f]{64}$'::text)),
                CONSTRAINT relationship_revisions_input_payload_check CHECK ((jsonb_typeof(input_payload) = 'object'::text)),
                CONSTRAINT relationship_revisions_relationship_type_check CHECK ((relationship_type ~ '^[a-z][a-z0-9_-]{0,49}$'::text))
            )
            SQL);
        $this->addSql('ALTER TABLE ONLY public.core_relationship_eval_queue ALTER COLUMN id SET DEFAULT nextval(\'public.relationship_eval_queue_id_seq\'::regclass)');
        $this->addSql('ALTER TABLE ONLY public.core_relationship_init_queue ALTER COLUMN id SET DEFAULT nextval(\'public.relationship_init_queue_id_seq\'::regclass)');
        $this->addSql('ALTER TABLE ONLY public.core_relationship_evaluation ALTER COLUMN id SET DEFAULT nextval(\'public.relationship_evaluations_id_seq\'::regclass)');
        $this->addSql('ALTER TABLE ONLY public.core_relationship_interaction_evaluation ALTER COLUMN id SET DEFAULT nextval(\'public.relationship_interaction_evaluations_id_seq\'::regclass)');
        $this->addSql('SELECT pg_catalog.setval(\'public.relationship_eval_queue_id_seq\', 1, false)');
        $this->addSql('SELECT pg_catalog.setval(\'public.relationship_init_queue_id_seq\', 1, false)');
        $this->addSql('SELECT pg_catalog.setval(\'public.relationship_evaluations_id_seq\', 1, false)');
        $this->addSql('SELECT pg_catalog.setval(\'public.relationship_interaction_evaluations_id_seq\', 1, false)');
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_eval_queue
                ADD CONSTRAINT relationship_eval_queue_npc_id_key UNIQUE (npc_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_eval_queue
                ADD CONSTRAINT relationship_eval_queue_pkey PRIMARY KEY (id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_init_queue
                ADD CONSTRAINT relationship_init_queue_npc_id_key UNIQUE (npc_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_init_queue
                ADD CONSTRAINT relationship_init_queue_pkey PRIMARY KEY (id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_actor_control_event
                ADD CONSTRAINT relationship_actor_control_events_pkey PRIMARY KEY (actor_identity_id, revision)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_actor_control
                ADD CONSTRAINT relationship_actor_controls_pkey PRIMARY KEY (actor_identity_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_evaluation_source
                ADD CONSTRAINT relationship_evaluation_sources_pkey PRIMARY KEY (evaluation_id, history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_evaluation
                ADD CONSTRAINT relationship_evaluations_pkey PRIMARY KEY (id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_evaluation
                ADD CONSTRAINT relationship_evaluations_session_id_request_id_response_his_key UNIQUE (session_id, request_id, response_history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_evaluation
                ADD CONSTRAINT relationship_interaction_eval_session_id_request_id_respons_key UNIQUE (session_id, request_id, response_history_event_id, listener_identity_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_evaluation
                ADD CONSTRAINT relationship_interaction_evaluations_pkey PRIMARY KEY (id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_prior
                ADD CONSTRAINT relationship_interaction_priors_pkey PRIMARY KEY (interaction_id, actor_identity_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_result_prior
                ADD CONSTRAINT relationship_interaction_result_priors_pkey PRIMARY KEY (result_history_event_id, actor_identity_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_result
                ADD CONSTRAINT relationship_interaction_results_interaction_id_key UNIQUE (interaction_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_result
                ADD CONSTRAINT relationship_interaction_results_job_id_key UNIQUE (job_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_result
                ADD CONSTRAINT relationship_interaction_results_pkey PRIMARY KEY (history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_response_input
                ADD CONSTRAINT relationship_response_inputs_pkey PRIMARY KEY (history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_response_input
                ADD CONSTRAINT relationship_response_inputs_session_id_request_id_key UNIQUE (session_id, request_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_response_source
                ADD CONSTRAINT relationship_response_sources_pkey PRIMARY KEY (response_history_event_id, source_history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_result_prior
                ADD CONSTRAINT relationship_result_priors_pkey PRIMARY KEY (result_history_event_id, prior_history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_result
                ADD CONSTRAINT relationship_results_evaluation_id_key UNIQUE (evaluation_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_result
                ADD CONSTRAINT relationship_results_job_id_key UNIQUE (job_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_result
                ADD CONSTRAINT relationship_results_pkey PRIMARY KEY (history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_revision_source
                ADD CONSTRAINT relationship_revision_sources_pkey PRIMARY KEY (relationship_history_event_id, source_history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_revision
                ADD CONSTRAINT relationship_revisions_pkey PRIMARY KEY (history_event_id)
            SQL);
        $this->addSql('CREATE INDEX relationship_interaction_listener ON public.core_relationship_interaction_evaluation USING btree (listener_identity_id, id)');
        $this->addSql('CREATE INDEX relationship_revisions_pair ON public.core_relationship_revision USING btree (actor_identity_id, subject_identity_id, history_event_id)');
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_actor_control_event
                ADD CONSTRAINT relationship_actor_control_ev_session_id_generation_contex_fkey FOREIGN KEY (session_id, generation, context_sequence) REFERENCES public.core_runtime_context(session_id, generation, snapshot_sequence)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_actor_control_event
                ADD CONSTRAINT relationship_actor_control_events_actor_identity_id_fkey FOREIGN KEY (actor_identity_id) REFERENCES public.core_actor_identity(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_actor_control
                ADD CONSTRAINT relationship_actor_controls_actor_identity_id_fkey FOREIGN KEY (actor_identity_id) REFERENCES public.core_actor_identity(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_evaluation_source
                ADD CONSTRAINT relationship_evaluation_sources_evaluation_id_fkey FOREIGN KEY (evaluation_id) REFERENCES public.core_relationship_evaluation(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_evaluation_source
                ADD CONSTRAINT relationship_evaluation_sources_history_event_id_fkey FOREIGN KEY (history_event_id) REFERENCES public.core_history_event(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_evaluation
                ADD CONSTRAINT relationship_evaluations_actor_identity_id_fkey FOREIGN KEY (actor_identity_id) REFERENCES public.core_actor_identity(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_evaluation
                ADD CONSTRAINT relationship_evaluations_response_history_event_id_fkey FOREIGN KEY (response_history_event_id) REFERENCES public.core_relationship_response_input(history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_evaluation
                ADD CONSTRAINT relationship_evaluations_session_id_request_id_fkey FOREIGN KEY (session_id, request_id) REFERENCES public.core_request_execution(session_id, request_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_evaluation
                ADD CONSTRAINT relationship_interaction_eval_session_id_generation_contex_fkey FOREIGN KEY (session_id, generation, context_sequence) REFERENCES public.core_runtime_context(session_id, generation, snapshot_sequence)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_evaluation
                ADD CONSTRAINT relationship_interaction_evaluat_response_history_event_id_fkey FOREIGN KEY (response_history_event_id) REFERENCES public.core_relationship_response_input(history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_evaluation
                ADD CONSTRAINT relationship_interaction_evaluations_listener_identity_id_fkey FOREIGN KEY (listener_identity_id) REFERENCES public.core_actor_identity(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_evaluation
                ADD CONSTRAINT relationship_interaction_evaluations_session_id_request_id_fkey FOREIGN KEY (session_id, request_id) REFERENCES public.core_request_execution(session_id, request_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_evaluation
                ADD CONSTRAINT relationship_interaction_evaluations_speaker_identity_id_fkey FOREIGN KEY (speaker_identity_id) REFERENCES public.core_actor_identity(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_prior
                ADD CONSTRAINT relationship_interaction_priors_actor_identity_id_fkey FOREIGN KEY (actor_identity_id) REFERENCES public.core_actor_identity(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_prior
                ADD CONSTRAINT relationship_interaction_priors_interaction_id_fkey FOREIGN KEY (interaction_id) REFERENCES public.core_relationship_interaction_evaluation(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_prior
                ADD CONSTRAINT relationship_interaction_priors_prior_history_event_id_fkey FOREIGN KEY (prior_history_event_id) REFERENCES public.core_relationship_revision(history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_result_prior
                ADD CONSTRAINT relationship_interaction_result_pr_result_history_event_id_fkey FOREIGN KEY (result_history_event_id) REFERENCES public.core_relationship_interaction_result(history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_result_prior
                ADD CONSTRAINT relationship_interaction_result_pri_prior_history_event_id_fkey FOREIGN KEY (prior_history_event_id) REFERENCES public.core_relationship_revision(history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_result_prior
                ADD CONSTRAINT relationship_interaction_result_priors_actor_identity_id_fkey FOREIGN KEY (actor_identity_id) REFERENCES public.core_actor_identity(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_result
                ADD CONSTRAINT relationship_interaction_results_history_event_id_fkey FOREIGN KEY (history_event_id) REFERENCES public.core_history_event(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_result
                ADD CONSTRAINT relationship_interaction_results_interaction_id_fkey FOREIGN KEY (interaction_id) REFERENCES public.core_relationship_interaction_evaluation(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_interaction_result
                ADD CONSTRAINT relationship_interaction_results_job_id_fkey FOREIGN KEY (job_id) REFERENCES public.core_worker_job(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_response_input
                ADD CONSTRAINT relationship_response_inputs_actor_identity_id_fkey FOREIGN KEY (actor_identity_id) REFERENCES public.core_actor_identity(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_response_input
                ADD CONSTRAINT relationship_response_inputs_history_event_id_fkey FOREIGN KEY (history_event_id) REFERENCES public.core_history_event(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_response_input
                ADD CONSTRAINT relationship_response_inputs_session_id_request_id_fkey FOREIGN KEY (session_id, request_id) REFERENCES public.core_request_execution(session_id, request_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_response_source
                ADD CONSTRAINT relationship_response_sources_response_history_event_id_fkey FOREIGN KEY (response_history_event_id) REFERENCES public.core_relationship_response_input(history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_response_source
                ADD CONSTRAINT relationship_response_sources_source_history_event_id_fkey FOREIGN KEY (source_history_event_id) REFERENCES public.core_history_event(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_result_prior
                ADD CONSTRAINT relationship_result_priors_prior_history_event_id_fkey FOREIGN KEY (prior_history_event_id) REFERENCES public.core_relationship_revision(history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_result_prior
                ADD CONSTRAINT relationship_result_priors_result_history_event_id_fkey FOREIGN KEY (result_history_event_id) REFERENCES public.core_relationship_result(history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_result
                ADD CONSTRAINT relationship_results_evaluation_id_fkey FOREIGN KEY (evaluation_id) REFERENCES public.core_relationship_evaluation(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_result
                ADD CONSTRAINT relationship_results_history_event_id_fkey FOREIGN KEY (history_event_id) REFERENCES public.core_history_event(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_result
                ADD CONSTRAINT relationship_results_job_id_fkey FOREIGN KEY (job_id) REFERENCES public.core_worker_job(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_revision_source
                ADD CONSTRAINT relationship_revision_sources_relationship_history_event_i_fkey FOREIGN KEY (relationship_history_event_id) REFERENCES public.core_relationship_revision(history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_revision_source
                ADD CONSTRAINT relationship_revision_sources_source_history_event_id_fkey FOREIGN KEY (source_history_event_id) REFERENCES public.core_history_event(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_revision
                ADD CONSTRAINT relationship_revisions_actor_identity_id_fkey FOREIGN KEY (actor_identity_id) REFERENCES public.core_actor_identity(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_revision
                ADD CONSTRAINT relationship_revisions_history_event_id_fkey FOREIGN KEY (history_event_id) REFERENCES public.core_history_event(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_revision
                ADD CONSTRAINT relationship_revisions_interaction_result_history_event_id_fkey FOREIGN KEY (interaction_result_history_event_id) REFERENCES public.core_relationship_interaction_result(history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_revision
                ADD CONSTRAINT relationship_revisions_prior_history_event_id_fkey FOREIGN KEY (prior_history_event_id) REFERENCES public.core_relationship_revision(history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_revision
                ADD CONSTRAINT relationship_revisions_result_history_event_id_fkey FOREIGN KEY (result_history_event_id) REFERENCES public.core_relationship_result(history_event_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_relationship_revision
                ADD CONSTRAINT relationship_revisions_subject_identity_id_fkey FOREIGN KEY (subject_identity_id) REFERENCES public.core_actor_identity(id)
            SQL);
        $this->addSql('ALTER TABLE public.core_worker_job ADD COLUMN relationship_evaluation_id bigint, ADD COLUMN relationship_interaction_id bigint');
        $this->addSql('ALTER TABLE public.core_worker_job DROP CONSTRAINT IF EXISTS worker_jobs_job_type_check');
        $this->addSql('ALTER TABLE public.core_worker_job ADD CONSTRAINT worker_jobs_job_type_check CHECK ((job_type = ANY (ARRAY[\'memory\'::text, \'relationship\'::text, \'profile\'::text, \'diary\'::text, \'tts\'::text, \'middleterm\'::text])))');
        $this->addSql('ALTER TABLE public.core_worker_job ADD CONSTRAINT worker_jobs_check CHECK (((relationship_interaction_id IS NULL) OR ((job_type = \'relationship\'::text) AND (relationship_evaluation_id IS NULL) AND (memory_batch_id IS NULL) AND (session_id IS NOT NULL) AND (actor_identity_id IS NOT NULL))))');
        $this->addSql('CREATE UNIQUE INDEX worker_jobs_active_relationship_evaluation ON public.core_worker_job USING btree (relationship_evaluation_id) WHERE ((job_type = \'relationship\'::text) AND (relationship_evaluation_id IS NOT NULL) AND (state = ANY (ARRAY[\'pending\'::text, \'running\'::text, \'ready\'::text])))');
        $this->addSql('CREATE UNIQUE INDEX worker_jobs_relationship_interaction ON public.core_worker_job USING btree (relationship_interaction_id) WHERE (relationship_interaction_id IS NOT NULL)');
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_worker_job
                ADD CONSTRAINT worker_jobs_relationship_evaluation_id_fkey FOREIGN KEY (relationship_evaluation_id) REFERENCES public.core_relationship_evaluation(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY public.core_worker_job
                ADD CONSTRAINT worker_jobs_relationship_interaction_id_fkey FOREIGN KEY (relationship_interaction_id) REFERENCES public.core_relationship_interaction_evaluation(id)
            SQL);
        $this->addSql('ALTER TABLE public.core_runtime_session ADD COLUMN relationship_dispatch_after timestamp with time zone');
        $this->addSql('ALTER TABLE public.core_worldknowledge_gameplay_state DROP CONSTRAINT IF EXISTS core_worldknowledge_gameplay_state_cursor');
        $this->addSql('ALTER TABLE public.core_worldknowledge_gameplay_state ADD COLUMN last_relationship_change_id bigint DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE public.core_worldknowledge_gameplay_state ADD CONSTRAINT core_worldknowledge_gameplay_state_cursor CHECK (((last_event_id >= 0) AND (last_milestone_id >= 0) AND (last_relationship_change_id >= 0)))');
        $this->addSql('ALTER TABLE public.core_history_event DROP CONSTRAINT IF EXISTS history_request_or_manual');
        $this->addSql('ALTER TABLE public.core_history_event ADD CONSTRAINT history_request_or_manual CHECK (((request_id IS NOT NULL) OR ((COALESCE((event_payload ->> \'type\'::text), \'\'::text) = ANY (ARRAY[\'relationship_manual\'::text, \'visual_manual\'::text, \'diary_control\'::text, \'middleterm_control\'::text, \'middleterm_regeneration\'::text, \'npc_editor\'::text, \'script_event\'::text])) AND (NOT ((event_payload ->> \'delivery_state\'::text) IS DISTINCT FROM \'derived\'::text)))))');
    }
}
