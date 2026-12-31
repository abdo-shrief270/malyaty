<?php

namespace App\Modules\Invoicing\Models;

use App\Modules\Attachments\Models\Attachment;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * What is on every invoice of the workspace, and the counter of their numbers. One row for a workspace, made when it is first
 * needed. Its attachment is the logo.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $business_name
 * @property string|null $tagline
 * @property string|null $address
 * @property string|null $payment_details
 * @property string|null $default_notes
 * @property string $default_language
 * @property int $due_days
 * @property string $prefix
 * @property int $next_number
 * @property int $digits
 * @property string|null $logo_attachment_id
 * @property-read Attachment|null $logo
 */
class InvoiceSettings extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $table = 'invoice_settings';

    protected $fillable = ['business_name', 'tagline', 'address', 'payment_details', 'default_notes', 'default_language', 'due_days', 'prefix', 'next_number', 'digits', 'logo_attachment_id'];

    /** Free text stays out of the activity log. */
    protected $hidden = ['address', 'payment_details', 'default_notes'];

    protected $attributes = ['due_days' => 14, 'prefix' => 'INV-', 'next_number' => 1, 'digits' => 4];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['due_days' => 'integer', 'next_number' => 'integer', 'digits' => 'integer'];
    }

    /**
     * @return BelongsTo<Attachment, $this>
     */
    public function logo(): BelongsTo
    {
        return $this->belongsTo(Attachment::class, 'logo_attachment_id');
    }

    /** As they are, also while there is no row yet. */
    public static function current(): self
    {
        return self::query()->first() ?? new self(self::defaults());
    }

    /** The row, held until the transaction ends. Whoever takes a number or types one does it under this lock. */
    public static function locked(): self
    {
        // In the raw: two members at once must both end up with the one row.
        self::query()->toBase()->insertOrIgnore([
            ...self::defaults(), 'id' => Str::lower((string) Str::ulid()),
            'workspace_id' => app(WorkspaceContext::class)->requireId('Settings of invoices'), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return self::query()->lockForUpdate()->firstOrFail();
    }

    /** The name on the invoices. */
    public function senderName(): string
    {
        return $this->business_name ?? self::workspace()->name;
    }

    public function numberText(?int $number = null): string
    {
        return $this->prefix.str_pad((string) ($number ?? $this->next_number), $this->digits, '0', STR_PAD_LEFT);
    }

    /**
     * A draft gives up its typed number. When the counter went past it, it goes back to it, or no invoice would ever have that
     * number. Call it on locked().
     */
    public function giveBack(?string $number): void
    {
        $counted = (int) Str::after((string) $number, $this->prefix);
        if ($counted > 0 && $counted < $this->next_number && $this->numberText($counted) === $number) {
            $this->update(['next_number' => $counted]);
        }
    }

    public static function workspace(): Workspace
    {
        $bound = app(WorkspaceContext::class)->requireWorkspace();

        return $bound instanceof Workspace ? $bound : Workspace::query()->findOrFail($bound->workspaceId());
    }

    /**
     * @return array{default_language: string}
     */
    private static function defaults(): array
    {
        return ['default_language' => self::workspace()->locale === 'en' ? 'en' : 'ar'];
    }
}
