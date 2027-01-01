<?php

namespace App\Modules\SharedExpenses\Models;

use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The part of one person in a shared expense, or the own part, which has no contact.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $shared_expense_id
 * @property int $position
 * @property string|null $contact_id
 * @property int $amount minor units of the transaction's currency
 * @property int|null $percent hundredths, as it was typed
 * @property string|null $due_id
 * @property-read Contact|null $contact
 * @property-read Due|null $due
 */
class Share extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $table = 'shared_expense_shares';

    protected $fillable = ['shared_expense_id', 'position', 'contact_id', 'amount', 'percent', 'due_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['position' => 'integer', 'amount' => 'integer', 'percent' => 'integer'];
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * @return BelongsTo<Due, $this>
     */
    public function due(): BelongsTo
    {
        return $this->belongsTo(Due::class);
    }
}
