<?php

namespace App\Modules\Dashboard\Support;

use App\Modules\Entitlements\Support\CapabilitiesBuilder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** The widgets of the acting member with their data, as `GET /dashboard` answers them. */
final class DashboardWidgets
{
    public function __construct(private readonly CapabilitiesBuilder $capabilities, private readonly WidgetSources $sources) {}

    /**
     * @param  list<string>|null  $only  keys to limit it to; what is not among the member's widgets is left out
     * @return list<array{key: string, data: mixed}> in the order of the member's layout
     */
    public function of(?array $only = null): array
    {
        // From the capabilities and nowhere else: they know the modules, the role, what is hidden and the order.
        $keys = array_column($this->capabilities->build()['widgets'], 'key');
        if ($only !== null) {
            $keys = array_values(array_intersect($keys, $only));
        }

        return array_map(fn (string $key): array => ['key' => $key, 'data' => $this->data($key)], $keys);
    }

    /**
     * Null when nothing makes it here, or when that failed: the other widgets are shown all the same. A source only reads,
     * so its transaction is always rolled back. That also ends one it left open, and one that a failed query aborted, in
     * which PostgreSQL would refuse every query of the next widgets.
     */
    private function data(string $key): mixed
    {
        try {
            $source = $this->sources->find($key);
            if ($source === null) {
                return null;
            }

            $level = DB::transactionLevel();
            DB::beginTransaction();
            try {
                // Written out in here, because a resource can also fail while it is turned into JSON.
                return json_decode(json_encode($source->data(), JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
            } finally {
                DB::rollBack($level);
            }
        } catch (Throwable $e) {
            // Named, and never skipped as a refusal that was meant for a client.
            report(new RuntimeException("The dashboard widget [{$key}] has no data because its source failed.", previous: $e));

            return null;
        }
    }
}
