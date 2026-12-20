<?php

require_once dirname(__DIR__, 3).'/managers/ListenerManager/Native/synth_runtime.php';
require_once dirname(__DIR__, 3).'/managers/CharacterManager/Native/synth_biography.php';

require_once __DIR__.'/fallout_content_catalog.php';

const SYNTH_FALLOUT_CONTENT_MIGRATION_VERSION = 20261008003;

// Install standard template/description rows; custom overlays and existing standard edits win.
function synthInstallFalloutContentPack(object $db,string $root,bool $fillExistingProfiles=false,bool $manageTransaction=true): array
{
    $pack=synthLoadFalloutContentPack($root);
    if (!$manageTransaction && (!method_exists($db,'isTransactionIdle') || $db->isTransactionIdle()!==false))
        throw new LogicException('Fallout content import requires an active caller-owned transaction');
    if ($manageTransaction && method_exists($db,'isTransactionIdle') && $db->isTransactionIdle()!==true)
        throw new LogicException('Fallout content import cannot own an existing transaction');
    if ($manageTransaction && (new \Synth\Core\DbManager\Dao\SessionTransactionDao($db))->begin()===false) throw new RuntimeException('Unable to begin Fallout content import');
    $filled=0;
    try {
        foreach ($pack['npcs'] as $row) {
            $fields=['npc_name'=> $row['npc_name']]+$row['fields'];
            if (!\Synth\Core\DbManager\Dao\NpcBiographyTemplateDao::current($db)->insertIfMissing($fields))
                throw new RuntimeException('Unable to import NPC template');
            if (isset($row['previous_factory_fields'])) {
                \Synth\Core\DbManager\Dao\NpcBiographyTemplateDao::current($db)->refreshFactoryBiography(
                    $row['npc_name'], $row['fields'], $row['previous_factory_fields']
                );
            }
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

// The CLI installs one content release as a single unit. Standalone importers
// retain their own transactions; this owner rolls back both imports and version
// recording together without committing any transaction supplied by its caller.
// Only automatic bootstrap may skip a non-pristine starter and return null.
function synthInstallFalloutContentBundle(object $db,string $root,bool $fillExistingProfiles=false,bool $starterOnly=false): ?array
{
    require_once dirname(__DIR__, 3).'/managers/WorldKnowledgeManager/Native/worldknowledge_catalog.php';
    if (!method_exists($db,'isTransactionIdle') || $db->isTransactionIdle()!==true)
        throw new LogicException('Fallout content bundle requires an idle PostgreSQL transaction');
    if ((new \Synth\Core\DbManager\Dao\SessionTransactionDao($db))->begin()===false) throw new RuntimeException('Unable to begin Fallout content bundle');
    try {
        $installer=new \Synth\Core\DbManager\Dao\WorldknowledgeInstallDao($db);
        $installer->lockBundle($starterOnly);
        if ($starterOnly && !$installer->lockAndCheckStarterContent()) {
            if ((new \Synth\Core\DbManager\Dao\SessionTransactionDao($db))->rollback()===false)
                throw new RuntimeException('Unable to close skipped Fallout content transaction');
            return null;
        }
        synthLoadFalloutContentPack($root);
        synthWorldKnowledgeLoadFactoryCatalog($root);
        synthWorldKnowledgeLoadNpcAccessTags($root);
        $report=synthInstallFalloutContentPack($db,$root,$fillExistingProfiles,false);
        $report['worldknowledge']=synthWorldKnowledgeInstallFactoryCatalog($db,$root,false);
        // Older populated installations have no unique key on this legacy table.
        if ($installer->lockCatalogVersions()===false
            || !\Synth\Core\DbManager\Dao\CatalogVersionDao::current($db)->recordVersion('fallout4_content_pack',SYNTH_FALLOUT_CONTENT_MIGRATION_VERSION))
            throw new RuntimeException('Unable to record Fallout content bundle version');
        if ((new \Synth\Core\DbManager\Dao\SessionTransactionDao($db))->commit()===false) throw new RuntimeException('Unable to commit Fallout content bundle');
    } catch (Throwable $error) { (new \Synth\Core\DbManager\Dao\SessionTransactionDao($db))->rollback();throw $error; }
    $report['content_version']=SYNTH_FALLOUT_CONTENT_MIGRATION_VERSION;
    return $report;
}
