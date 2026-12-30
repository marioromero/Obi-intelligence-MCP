<?php

namespace App\Services;

final class DemoSnapshotService
{
    /**
     * Return a deterministic synthetic fixture shared by REST and MCP.
     *
     * @return array{demo: bool, message: string, items: list<array{id: int, name: string}>, item_count: int}
     */
    public function snapshot(): array
    {
        return [
            'demo' => true,
            'message' => 'OBI synthetic demo fixture',
            'items' => [
                ['id' => 1, 'name' => 'alpha'],
                ['id' => 2, 'name' => 'beta'],
            ],
            'item_count' => 2,
        ];
    }
}
