<?php

// Settings search can link only saved records available on the connector editor first page.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use Synth\Core\DbManager\Editor\EntityEditor;

final class ConnectorCatalog {
    /**
     * Keep the editor's first page intact even when a stored ID cannot be linked.
     *
     * @return array{items: list<array{id: int, label: string}>, truncated: bool}
     */
    public static function read(string $kind): array {
        $rows = EntityEditor::createDefault()->connectorLabels($kind);
        $truncated = count($rows) > EntityEditor::MAX_LIMIT;
        if ($truncated) {
            array_pop($rows);
        }

        $items = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if ($id > 0 && $id <= 9007199254740991) {
                $items[] = ['id' => $id, 'label' => (string) $row['label']];
            }
        }

        return ['items' => $items, 'truncated' => $truncated];
    }
}
