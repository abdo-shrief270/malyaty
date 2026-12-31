<?php

namespace App\Modules\Admin\Support;

/**
 * The parts of the panel, in the order they are shown: `sections` of GET /admin/session. A module that brings a part of
 * its own adds it in its provider: `$this->app->make(PanelSections::class)->add('growth', order: 10)`. One list for
 * everybody: every super-admin may open all of them.
 */
final class PanelSections
{
    /** @var array<string, int> */
    private array $sections = ['users' => 40, 'workspaces' => 50, 'plans' => 60, 'modules' => 70, 'audit_log' => 110];

    public function add(string $key, int $order): void
    {
        $this->sections[$key] = $order;
    }

    /** @return list<string> */
    public function all(): array
    {
        asort($this->sections);

        return array_keys($this->sections);
    }
}
