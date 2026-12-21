<?php

require_once dirname(__DIR__, 3).'/managers/ListenerManager/Native/synth_runtime.php';
require_once dirname(__DIR__, 3).'/managers/CharacterManager/Native/synth_biography.php';

require_once __DIR__.'/fallout_content_catalog.php';

// Insert or replace the factory template/description rows of one content pack file; custom overlays win and are never
// written. Called by the catalog sync (managers/CatalogSync) on its per-pack transaction.
function synthInstallFalloutContentPack(object $db,string $root,bool $fillExistingProfiles=false,bool $manageTransaction=true,string $file='fallout4_content_pack.json'): array
{
    $pack=synthLoadFalloutContentPack($root,$file);
    if (!$manageTransaction && (!method_exists($db,'isTransactionIdle') || $db->isTransactionIdle()!==false))
        throw new LogicException('Fallout content import requires an active caller-owned transaction');
    if ($manageTransaction && method_exists($db,'isTransactionIdle') && $db->isTransactionIdle()!==true)
        throw new LogicException('Fallout content import cannot own an existing transaction');
    if ($manageTransaction && (new \Synth\Core\DbManager\Dao\SessionTransactionDao($db))->begin()===false) throw new RuntimeException('Unable to begin Fallout content import');
    $filled=0;
    try {
        foreach ($pack['npcs'] as $row) {
            $fields=['npc_name'=> $row['npc_name']]+$row['fields'];
            if (!\Synth\Core\DbManager\Dao\NpcBiographyTemplateDao::current($db)->upsertFactory($fields))
                throw new RuntimeException('Unable to import NPC template');
            $reference=($row['mapping_kind'] ?? 'base')==='reference';
            $mappingIds=$reference ? [$row['reference_local_formid']]
                : array_merge([$row['baseid']],$row['base_aliases'] ?? []);
            foreach ($mappingIds as $mappingId)
                if (!\Synth\Core\DbManager\Dao\NpcBiographyTemplateActorDao::current($db)->insertMappingIfMissing(
                    $row['npc_name'],$reference,$row['plugin'],$mappingId,$row['display_name'],(bool)$row['is_nonverbal_creature']))
                    throw new RuntimeException('Unable to import NPC stable mapping');
        }
        \Synth\Core\Entities\System\ItemDescription::seedStock($db, $pack['items']);
        if ($fillExistingProfiles) {
            $names=array_column($pack['npcs'],'npc_name');
            $profiles=\Synth\Core\DbManager\Dao\NpcDao::current($db)->lockUnlockedProfilesWithOrigin();
            foreach ($profiles as $profile) {
                $template=synth_fetch_bio_template($db,$profile['npc_name'],$profile['refid'] ?? '',$profile['base'] ?? '',$profile['origin_plugin']);
                if (!$template || !in_array($template['npc_name'],$names,true)) continue;
                $updates=[];
                foreach (SYNTH_FALLOUT_CONTENT_FIELDS as $field) {
                    // Authored expertise is filled only as part of the background, never into skills.
                    if ($field==='skills') continue;
                    $current=trim(strval($profile[$field] ?? ''));
                    $placeholder=($field==='personality' && $current==='A Fallout 4 wasteland resident. Replace this generated SYNTH seed profile with richer character data when available.')
                        || ($field==='speechstyle' && $current==='Speaks plainly and reacts to the Sole Survivor and the current situation.');
                    $value=trim(strval($template[$field] ?? ''));
                    if ($field==='npc_static_bio') $value=synth_biography_background($value,strval($template['skills'] ?? ''));
                    if (($current==='' || $placeholder) && $value!=='') {
                        $updates[$field]=$value;
                    }
                }
                if ($updates!==[]) {
                    if (!\Synth\Core\DbManager\Dao\NpcDao::current($db)->fillUnlockedProfile(intval($profile['id']),$updates))
                        throw new RuntimeException('Unable to fill existing NPC profile');
                    ++$filled;
                }
            }
        }
        if ($manageTransaction && (new \Synth\Core\DbManager\Dao\SessionTransactionDao($db))->commit()===false) throw new RuntimeException('Unable to commit Fallout content import');
    } catch (Throwable $error) { if ($manageTransaction) (new \Synth\Core\DbManager\Dao\SessionTransactionDao($db))->rollback();throw $error; }
    return ['npc_templates'=>count($pack['npcs']),'item_descriptions'=>count($pack['items']),
        'profiles_filled'=>$filled,'custom_content_preserved'=>true];
}
