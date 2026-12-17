<?php

namespace Synth\Core\DbManager\Dao;

require_once dirname(__DIR__, 3).'/workers/Profiles/Native/synth_profile_state.php';

// Character registry reads. Registered = an existing actor_identity-bound NPC row with a profile and its
// primary LLM connector; never resolved by display name.
class CharacterDao
{
    // Bind the registered primary to the actor and profile revisions read with it. No credentials enter the digest.
    // An enabled backup plan needs its own ordered fingerprint before it can qualify.
    public const PREVIEW_PLAN = <<<'SQL'
        CASE WHEN coalesce(lower(p.metadata->>'LLM_FALLBACK_ENABLED'), 'false') IN ('false','0','off','no','')
             THEN encode(sha256(convert_to(jsonb_build_array(
                 'primary_v1', a.id, a.playthrough_id, a.xmin::text, n.id, n.xmin::text, p.id, p.xmin::text,
                 p.llm_primary_id, c.id, c.xmin::text, c.driver, c.model, c.url, c.max_tokens,
                 c.temperature, c.top_p, c.presence_penalty, c.frequency_penalty, c.reasoning_model
             )::text, 'UTF8')), 'hex') END
        SQL;

    public function __construct(private $db) {}

    public function registered(string $fullFormId, string $originPlugin, string $playthroughId): ?array
    {
        return $this->one("SELECT a.id AS identity_id, n.id AS npc_id, p.id AS profile_id, c.*,
            ".self::PREVIEW_PLAN." AS preview_plan
            FROM public.core_actor_identity a JOIN public.core_npc n ON n.actor_identity_id=a.id
            JOIN public.core_profiles p ON p.id=n.profile_id JOIN core_llm_connector c ON c.id=p.llm_primary_id
            WHERE a.game='fo4' AND upper(a.full_form_id)=upper($1) AND lower(a.origin_plugin)=lower($2)
                AND a.playthrough_id=$3 LIMIT 1", [$fullFormId, $originPlugin, $playthroughId]);
    }

    /**
     * Why a typed runtime-actor reference cannot be admitted (the resolver's reason), or null when it resolves. The wire's
     * origin_plugin is ignored for runtime actors (they have no origin plugin).
     */
    public function runtimeTargetReason(string $playthroughId, array $target): ?string
    {
        unset($target['origin_plugin']);
        $resolution = \Synth\Managers\ReferenceResolver\ReferenceResolver::over($this->db)->resolve($playthroughId, $target, null);
        return $resolution->status === \Synth\Managers\ReferenceResolver\Resolution::RESOLVED ? null : $resolution->reason;
    }

    /** Runtime full form IDs of the other identities registered for the same plugin and playthrough. */
    public function otherFormIds(string $originPlugin, string $playthroughId, int $identityId): array
    {
        $result = $this->db->execQuery("SELECT full_form_id FROM public.core_actor_identity WHERE game='fo4'
            AND lower(origin_plugin)=lower($1) AND playthrough_id=$2 AND id<>$3", [$originPlugin, $playthroughId, $identityId]);
        if (!$result) throw new \RuntimeException('Unable to read actor identities');
        return array_map('strval', array_column(pg_fetch_all($result) ?: [], 'full_form_id'));
    }

    public function npc(int $id): ?array
    {
        return $this->one('SELECT * FROM public.core_npc WHERE id=$1', [$id]);
    }

    public function profile(int $id): ?array
    {
        return $this->one('SELECT * FROM public.core_profiles WHERE id=$1', [$id]);
    }

    /** One LLM connector row by id, or null when there is none. */
    public function connector(int $id): ?array
    {
        return $this->one('SELECT * FROM public.core_llm_connector WHERE id=$1', [$id]);
    }

    /** Latest dynamic NPC profile revision visible to the admitted event's save for exactly this identity: null
     *  when none is eligible; throws when it cannot be read. */
    public function savedProfile(array $event, int $identityId): ?array
    {
        return synth_profile_visible($this->db, $event, $identityId, strict: true);
    }

    /** How many NPC profiles exist, for the read-only health check; throws when the table cannot be read. */
    public function availableCount(): int
    {
        $result = $this->db->execQuery('SELECT COUNT(*) AS total FROM public.core_npc', []);
        $row = $result ? pg_fetch_assoc($result) : false;
        if (!is_array($row)) throw new \RuntimeException('Unable to count NPC profiles');
        return intval($row['total'] ?? 0);
    }

    private function one(string $sql, array $params): ?array
    {
        $result = $this->db->execQuery($sql, $params);
        $row = $result ? pg_fetch_assoc($result) : false;
        return is_array($row) ? $row : null;
    }
}
