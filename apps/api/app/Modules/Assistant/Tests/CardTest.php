<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Ai\Support\AiConsents;
use App\Modules\Assistant\Models\ProposedAction;
use App\Modules\Assistant\Support\Card;
use App\Modules\Categories\Models\Category;
use App\Modules\Contacts\Actions\SaveContact;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\Due;
use App\Modules\Entitlements\Actions\SwitchModule;
use App\Modules\Entitlements\Models\ModulePause;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    $this->travelTo('2026-12-31 12:00:00');
    chatting($this);
    $this->category = fn (string $kind = 'expense') => Tenants::within($this->workspace, fn () => Category::query()->where('kind', $kind)->whereNull('system_key')->orderBy('id')->firstOrFail());
    $this->balance = fn (?Account $of = null) => Tenants::within($this->workspace, fn () => Account::query()->findOrFail(($of ?? $this->cash)->id)->current_balance->amount);
    $this->contact = fn (string $name = 'Delta') => Tenants::within($this->workspace, fn () => app(SaveContact::class)->handle(null, ['name' => $name, 'is_client' => true]), $this->owner);
    $this->due = fn (Contact $contact, int $amount = 900000) => api($this)->postJson('/api/v1/dues', ['contact_id' => $contact->id, 'direction' => 'receivable', 'title' => 'Website', 'amount' => ['amount' => $amount, 'currency' => 'EGP']])->assertCreated()->json('data');
});

it('prepares an expense, saves nothing, and saves it on the tap', function () {
    $category = ($this->category)();
    $this->claude->calls('record_transaction', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => '500', 'description' => 'Internet', 'category_id' => $category->id, 'say' => 'From Cash. Save it?']);
    $message = say($this);
    $action = $message['actions'][0];

    expect($message['content'])->toBe('From Cash. Save it?')
        ->and($this->claude->requests)->toHaveCount(1)
        ->and($action['status'])->toBe('proposed')
        ->and($action['card'])->toMatchArray(['title' => 'Expense', 'icon' => 'arrow-up-right', 'summary' => 'Internet', 'amount' => ['amount' => 50000, 'currency' => 'EGP'], 'sign' => 0, 'is_danger' => false, 'link' => null])
        ->and(rows($action['card']))->toBe(['From' => 'Cash', 'Category' => $category->name, 'For' => 'Internet', 'Date' => '2026-12-31'])
        ->and(transactionsOf($this))->toBe(0)
        ->and(($this->balance)())->toBe(100000);

    $done = confirm($this, $action['id'])->assertOk()->assertContract()->json('data');

    $transaction = Tenants::within($this->workspace, fn () => Transaction::query()->sole());
    expect($done['status'])->toBe('done')
        ->and($done['card']['link'])->toBe(['type' => 'transaction', 'id' => $transaction->id])
        ->and($transaction)->status->toBe('posted')->created_by->toBe($this->owner->id)
        ->and(($this->balance)())->toBe(50000);
    Transactions::assertBalanced($this->workspace);

    Tenants::within($this->workspace, function () {
        $log = ActivityLog::query()->where('action', 'assistant.action_done')->sole();
        expect($log)->private_to->toBe($this->owner->id)->and($log->changes)->toBe(['tool' => 'record_transaction'])
            ->and(ActivityLog::query()->where('action', 'like', 'transaction.%')->pluck('user_id')->unique()->all())->toBe([$this->owner->id]);
    });
});

it('saves once, however often it is tapped', function () {
    $action = proposed($this, 'record_transaction', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => '5']);
    confirm($this, $action['id'])->assertOk();
    confirm($this, $action['id'])->assertOk()->assertJsonPath('data.status', 'done');

    expect(transactionsOf($this))->toBe(1);
    api($this)->postJson("/api/v1/assistant/actions/{$action['id']}/dismiss")->assertApiError(409, 'assistant_action_closed')->assertContract();
});

it('does nothing with a card that was dismissed', function () {
    $action = proposed($this, 'record_transaction', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => '5']);
    api($this)->postJson("/api/v1/assistant/actions/{$action['id']}/dismiss")->assertOk()->assertContract()->assertJsonPath('data.status', 'dismissed');

    confirm($this, $action['id'])->assertApiError(409, 'assistant_action_closed')->assertContract();
    expect(transactionsOf($this))->toBe(0);
});

it('lets nobody else touch a card', function () {
    $action = proposed($this, 'record_transaction', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => '5']);
    $admin = Tenants::member($this->workspace, Role::ADMIN);

    confirm($this, $action['id'], $admin)->assertNotFound();
    api($this, $admin)->postJson("/api/v1/assistant/actions/{$action['id']}/dismiss")->assertNotFound();
    api($this, in: Tenants::workspace($this->owner))->postJson("/api/v1/assistant/actions/{$action['id']}/confirm", ['revision' => 1])->assertNotFound();
    expect(actionStatus($this, $action['id']))->toBe('proposed');
});

it('keeps the day it was prepared for', function () {
    $action = proposed($this, 'record_transaction', ['type' => 'income', 'account_id' => $this->cash->id, 'amount' => '5']);
    expect($action['card'])->toMatchArray(['title' => 'Income', 'sign' => 1]);

    $this->travel(1)->days();
    confirm($this, $action['id'])->assertOk();

    expect(Tenants::within($this->workspace, fn () => Transaction::query()->sole()->occurred_on))->toBe('2026-12-31');
});

it('shows the card again when something changed meanwhile', function () {
    $action = proposed($this, 'record_transaction', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => '5']);
    Tenants::within($this->workspace, fn () => Account::query()->findOrFail($this->cash->id)->update(['name' => 'Drawer']));

    expect($action['revision'])->toBe(1);
    confirm($this, $action['id'], revision: 1)->assertApiError(409, 'assistant_action_changed')->assertContract();
    expect(transactionsOf($this))->toBe(0)->and(actionStatus($this, $action['id']))->toBe('proposed');

    // The old card is still on another screen, where nobody has seen the new one.
    confirm($this, $action['id'], revision: 1)->assertApiError(409, 'assistant_action_changed');
    api($this)->postJson("/api/v1/assistant/actions/{$action['id']}/confirm")->assertApiError(422, 'validation_failed')->assertContract();
    expect(transactionsOf($this))->toBe(0);

    $done = confirm($this, $action['id'], revision: 2)->assertOk()->json('data');
    expect(rows($done['card'])['From'])->toBe('Drawer')->and($done['revision'])->toBe(2)->and(transactionsOf($this))->toBe(1);
    // What is done answers with itself, whatever was on the screen.
    confirm($this, $action['id'], revision: 1)->assertOk()->assertJsonPath('data.status', 'done');
    expect(transactionsOf($this))->toBe(1);
});

it('says why it cannot be done any more, and does nothing', function () {
    $action = proposed($this, 'record_transaction', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => '5']);
    api($this)->postJson("/api/v1/accounts/{$this->cash->id}/archive")->assertOk();

    $message = confirm($this, $action['id'])->assertApiError(409, 'assistant_action_failed')->assertContract()->json('error.message');

    expect($message)->not->toBe('')->and(transactionsOf($this))->toBe(0)->and(actionStatus($this, $action['id']))->toBe('failed');
});

it('checks the permissions again on the tap', function () {
    $member = Tenants::member($this->workspace);
    DB::table('ai_consents')->insert(['id' => strtolower((string) Str::ulid()), 'user_id' => $member->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);
    $this->claude->calls('record_transaction', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => '5']);
    $action = say($this, 'I paid 5', $member)['actions'][0];
    DB::table('workspace_members')->where('user_id', $member->id)->update(['role_id' => Role::system(Role::VIEWER)->id]);

    confirm($this, $action['id'], $member)->assertApiError(409, 'assistant_action_failed');
    expect(transactionsOf($this))->toBe(0);
});

it('lets Claude correct itself', function () {
    $this->claude->calls('record_transaction', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => 'five'])
        ->calls('record_transaction', ['type' => 'expense', 'account_id' => '../me', 'amount' => '5'])
        ->calls('record_transaction', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => '5', 'date' => 'yesterday'])
        ->calls('no_such_tool')
        ->calls('record_transaction', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => '5']);

    expect(say($this)['actions'])->toHaveCount(1)
        ->and($this->claude->toolResult(1)['code'])->toBe('invalid_input')
        ->and($this->claude->toolResult(2)['code'])->toBe('invalid_input')
        ->and($this->claude->toolResult(3))->toMatchArray(['code' => 'validation_failed'])
        ->and($this->claude->requests[3]['messages'][6]['content'][0]['is_error'])->toBeTrue();
});

it('prepares several at once, and a corrected one takes the place of the old', function () {
    $input = ['type' => 'expense', 'account_id' => $this->cash->id];
    $this->claude->callsAll([['record_transaction', [...$input, 'amount' => '5']], ['record_transaction', [...$input, 'amount' => '7', 'more_to_do' => false]]]);
    $first = api($this)->postJson('/api/v1/assistant/conversations', ['text' => '5 and 7'])->json('data');
    [$five, $seven] = $first['messages'][1]['actions'];
    expect($first['messages'][1]['content'])->toBe('Here they are. Which ones shall I save?');

    $this->claude->calls('record_transaction', [...$input, 'amount' => '6', 'replaces' => $five['id']]);
    $second = api($this)->postJson("/api/v1/assistant/conversations/{$first['id']}/messages", ['text' => '6, not 5'])->assertOk()->json('data.messages');

    expect($second[1]['actions'][0]['status'])->toBe('dismissed')->and($second[1]['actions'][1]['status'])->toBe('proposed')
        ->and($second[3]['actions'][0]['card']['amount']['amount'])->toBe(600)
        ->and($this->claude->requests[1]['messages'][2]['content'][0]['text'])->toContain($seven['id'])->toContain('"status":"proposed"');
});

it('goes on after a card when there is more to do', function () {
    $this->claude->calls('record_transaction', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => '5', 'more_to_do' => true])
        ->calls('show_answer', ['say' => 'Ready, and you spent nothing else today.']);

    expect(say($this))->toMatchArray(['content' => 'Ready, and you spent nothing else today.'])->actions->toHaveCount(1);
});

it('leaves no card when the answer fails half way', function () {
    $this->claude->calls('record_transaction', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => '5', 'more_to_do' => true])->fails();

    expect(say($this)['status'])->toBe('failed')->and(Tenants::within($this->workspace, fn () => ProposedAction::query()->count()))->toBe(0);
});

it('speaks the language of the request, on the same card', function () {
    $this->claude->calls('record_transaction', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => '5']);
    $chat = api($this)->withHeader('Accept-Language', 'ar')->postJson('/api/v1/assistant/conversations', ['text' => 'دفعت 5'])->json('data');
    expect($chat['messages'][1]['content'])->toBe('جهّزته لك. هل أحفظه؟')->and($chat['messages'][1]['actions'][0]['card']['title'])->toBe('مصروف');

    api($this)->withHeader('Accept-Language', 'en')->getJson("/api/v1/assistant/conversations/{$chat['id']}")->assertJsonPath('data.messages.1.actions.0.card.title', 'Expense');
});

it('says what the button does, in both languages', function (string $title, string $en, string $ar) {
    foreach (['en' => $en, 'ar' => $ar] as $locale => $words) {
        app()->setLocale($locale);
        $card = Card::of($title, 'x')->render('proposed');
        expect("{$card['button']} / {$card['done']}")->toBe($words);
    }
})->with([
    ['expense', 'Save / Saved', 'حفظ / تم الحفظ'],
    ['delete_account', 'Delete / Deleted', 'حذف / تم الحذف'],
    ['delete_stages', 'Delete / Deleted', 'حذف / تم الحذف'],
    ['remove_income', 'Remove / Removed', 'إزالة / تمت الإزالة'],
    ['send_invoice', 'Send / Sent', 'إرسال / تم الإرسال'],
    ['cancel_invoice', 'Cancel the invoice / Cancelled', 'إلغاء الفاتورة / أُلغيت'],
    ['feature_off', 'Switch off / Switched off', 'إيقاف / تم الإيقاف'],
]);

it('moves money between accounts', function () {
    $bank = Accounts::make($this->workspace, ['name' => 'CIB', 'type' => 'bank'], 500000);
    $action = proposed($this, 'record_transfer', ['from_account_id' => $bank->id, 'to_account_id' => $this->cash->id, 'amount' => '1000']);
    expect($action['card']['title'])->toBe('Transfer')->and(rows($action['card']))->toBe(['From' => 'CIB', 'Into' => 'Cash', 'Date' => '2026-12-31']);

    confirm($this, $action['id'])->assertOk();
    expect(($this->balance)())->toBe(200000)->and(($this->balance)($bank))->toBe(400000);
});

it('changes and removes a transaction', function () {
    $taxi = Transactions::expense($this->workspace, $this->cash, 12000, ['description' => 'Taxi', 'occurred_on' => '2026-12-30']);
    $category = ($this->category)();

    $change = proposed($this, 'change_transaction', ['transaction_id' => $taxi->id, 'amount' => '100', 'date' => '2026-12-29', 'category_id' => $category->id]);
    expect(rows($change['card']))->toBe(['Amount' => [['amount' => 12000, 'currency' => 'EGP'], ['amount' => 10000, 'currency' => 'EGP']], 'Category' => $category->name, 'Date' => ['2026-12-30', '2026-12-29']]);
    confirm($this, $change['id'])->assertOk();
    expect(($this->balance)())->toBe(90000);

    $remove = proposed($this, 'remove_transaction', ['transaction_id' => $taxi->id, 'reason' => 'Entered twice']);
    expect($remove['card'])->toMatchArray(['title' => 'Remove this expense?', 'is_danger' => true, 'note' => 'It stays in your list, marked as cancelled.'])
        ->and(rows($remove['card']))->toBe(['What' => 'Taxi', 'From' => 'Cash', 'Date' => '2026-12-29', 'Why' => 'Entered twice'])
        ->and(($this->balance)())->toBe(90000);
    confirm($this, $remove['id'])->assertOk();
    expect(($this->balance)())->toBe(100000);
});

it('opens accounts, changes them and corrects a balance', function () {
    $new = proposed($this, 'create_account', ['type' => 'bank', 'name' => 'Savings', 'currency' => 'USD', 'balance' => '10000']);
    expect($new['card'])->toMatchArray(['title' => 'New account', 'amount' => ['amount' => 1000000, 'currency' => 'USD']])
        ->and(api($this)->getJson('/api/v1/me/capabilities')->json('modules.multi_currency.state'))->not->toBe('enabled');
    confirm($this, $new['id'])->assertOk();
    // The account calls for it, as when it is made on its page.
    expect(api($this)->getJson('/api/v1/me/capabilities')->json('modules.multi_currency.state'))->toBe('enabled');

    $fix = proposed($this, 'correct_balance', ['account_id' => $this->cash->id, 'balance' => '900.50']);
    expect(rows($fix['card']))->toBe(['Account' => 'Cash', 'Balance' => [['amount' => 100000, 'currency' => 'EGP'], ['amount' => 90050, 'currency' => 'EGP']], 'Date' => '2026-12-31']);
    confirm($this, $fix['id'])->assertOk();
    expect(($this->balance)())->toBe(90050);

    $rename = proposed($this, 'change_account', ['account_id' => $this->cash->id, 'name' => 'Drawer', 'is_archived' => true]);
    expect(rows($rename['card']))->toBe(['Account' => ['Cash', 'Drawer'], 'Put away' => ['No', 'Yes']]);
    confirm($this, $rename['id'])->assertOk();
    $back = proposed($this, 'change_account', ['account_id' => $this->cash->id, 'is_archived' => false]);
    confirm($this, $back['id'])->assertOk();
    expect(Tenants::within($this->workspace, fn () => Account::query()->findOrFail($this->cash->id)))->name->toBe('Drawer')->is_archived->toBeFalse();
});

it('keeps contacts and what they owe', function () {
    $contact = proposed($this, 'save_contact', ['name' => 'Delta Marketing', 'is_client' => true, 'phone' => '0100 123 4567']);
    expect(rows($contact['card']))->toMatchArray(['Name' => 'Delta Marketing', 'Who they are' => 'Client']);
    $id = confirm($this, $contact['id'])->assertOk()->json('data.card.link.id');

    $due = proposed($this, 'save_due', ['contact_id' => $id, 'direction' => 'receivable', 'title' => 'Website', 'amount' => '9000', 'due_on' => '2027-01-15']);
    expect($due['card'])->toMatchArray(['title' => 'Owed to you', 'summary' => 'Website'])->and(rows($due['card']))->toBe(['With' => 'Delta Marketing', 'For' => 'Website', 'Due on' => '2027-01-15']);
    $dueId = confirm($this, $due['id'])->assertOk()->json('data.card.link.id');

    $part = proposed($this, 'settle_due', ['due_id' => $dueId, 'account_id' => $this->cash->id, 'amount' => '4000']);
    expect($part['card'])->toMatchArray(['title' => 'Payment received', 'sign' => 1, 'amount' => ['amount' => 400000, 'currency' => 'EGP']])
        ->and(rows($part['card']))->toMatchArray(['From' => 'Delta Marketing', 'For' => 'Website', 'Into' => 'Cash', 'Still owed' => ['amount' => 500000, 'currency' => 'EGP']]);
    confirm($this, $part['id'])->assertOk();
    confirm($this, proposed($this, 'settle_due', ['due_id' => $dueId, 'account_id' => $this->cash->id])['id'])->assertOk();

    expect(Tenants::within($this->workspace, fn () => Due::query()->findOrFail($dueId)->status))->toBe('settled')
        ->and(($this->balance)())->toBe(1000000);
});

it('changes a contact and a due, and deletes what was a mistake', function () {
    $contact = ($this->contact)();
    $due = ($this->due)($contact);

    $change = proposed($this, 'save_contact', ['contact_id' => $contact->id, 'name' => 'Delta Co', 'is_vendor' => true]);
    expect(rows($change['card']))->toBe(['Name' => ['Delta', 'Delta Co'], 'Who they are' => ['Client', 'Client, Vendor']]);
    confirm($this, $change['id'])->assertOk();

    $less = proposed($this, 'save_due', ['due_id' => $due['id'], 'amount' => '8000']);
    expect($less['card']['title'])->toBe('Change what is owed to you');
    confirm($this, $less['id'])->assertOk();

    $delete = proposed($this, 'delete_record', ['type' => 'due', 'id' => $due['id']]);
    expect($delete['card'])->toMatchArray(['is_danger' => true, 'note' => 'It is deleted for good.', 'amount' => ['amount' => 800000, 'currency' => 'EGP']]);
    confirm($this, $delete['id'])->assertOk()->assertJsonPath('data.card.link', null);
    expect(Tenants::within($this->workspace, fn () => Due::query()->count()))->toBe(0);
});

it('keeps categories, features and settings', function () {
    $category = proposed($this, 'save_category', ['name' => 'Internet', 'kind' => 'expense']);
    expect(rows($category['card']))->toBe(['Name' => 'Internet', 'Kind' => 'Expense']);
    $id = confirm($this, $category['id'])->assertOk()->json('data.card.link.id');
    $parent = ($this->category)();
    $under = proposed($this, 'save_category', ['category_id' => $id, 'parent_id' => $parent->id]);
    expect(rows($under['card']))->toBe(['Under' => $parent->name]);
    confirm($this, $under['id'])->assertOk();

    $feature = proposed($this, 'switch_feature', ['key' => 'multi_currency', 'enabled' => true]);
    expect($feature['card']['rows'][0])->toMatchArray(['type' => 'feature', 'value' => 'multi_currency']);
    confirm($this, $feature['id'])->assertOk();
    expect(api($this)->getJson('/api/v1/me/capabilities')->json('modules.multi_currency.state'))->toBe('enabled');

    $settings = proposed($this, 'change_settings', ['name' => 'Studio', 'persona' => 'freelancer']);
    expect(rows($settings['card']))->toBe(['Name' => ['Test workspace', 'Studio'], 'Used for' => ['My own money', 'Freelance work']]);
    confirm($this, $settings['id'])->assertOk();
    expect($this->workspace->refresh()->name)->toBe('Studio');
});

it('leaves a private transaction private', function () {
    $box = Accounts::make($this->workspace, ['name' => 'Box', 'visibility' => 'private'], 5000, as: $this->owner);
    $action = proposed($this, 'record_transaction', ['type' => 'expense', 'account_id' => $box->id, 'amount' => '5', 'is_private' => true]);
    expect(rows($action['card']))->toMatchArray(['Who sees it' => 'Only you']);
    confirm($this, $action['id'])->assertOk();

    $member = Tenants::member($this->workspace);
    api($this, $member)->getJson('/api/v1/transactions')->assertJsonPath('data', []);
});

it('says so when others would see what was private, or not see what they saw', function () {
    $everyone = 'Everyone who may see accounts here';
    $box = Accounts::make($this->workspace, ['name' => 'Box', 'visibility' => 'private'], 5000, as: $this->owner);

    $gift = Transactions::expense($this->workspace, $box, 500, ['description' => 'Gift'], as: $this->owner);
    $share = proposed($this, 'change_transaction', ['transaction_id' => $gift->id, 'account_id' => $this->cash->id]);
    expect(rows($share['card']))->toBe(['Account' => ['Box', 'Cash'], 'Who sees it' => ['Only you', $everyone]]);
    confirm($this, $share['id'])->assertOk();
    $hide = proposed($this, 'change_transaction', ['transaction_id' => $gift->id, 'account_id' => $box->id]);
    expect(rows($hide['card']))->toMatchArray(['Who sees it' => [$everyone, 'Only you']]);

    $category = ($this->category)();
    $club = proposed($this, 'save_scheduled', ['kind' => 'subscription', 'title' => 'Club', 'amount' => '10', 'account_id' => $box->id, 'category_id' => $category->id, 'frequency' => 'monthly', 'starts_on' => '2027-01-01']);
    expect(rows($club['card']))->toMatchArray(['Who sees it' => 'Only you']);
    $id = confirm($this, $club['id'])->assertOk()->json('data.card.link.id');
    $share = proposed($this, 'save_scheduled', ['scheduled_id' => $id, 'account_id' => $this->cash->id]);
    expect(rows($share['card']))->toBe(['From' => ['Box', 'Cash'], 'Who sees it' => ['Only you', $everyone]]);
});

it('keeps what repeats: adds it, records a day, pauses and stops it', function () {
    $category = ($this->category)();
    $rent = proposed($this, 'save_scheduled', ['kind' => 'recurring_expense', 'title' => 'Rent', 'amount' => '300', 'account_id' => $this->cash->id, 'category_id' => $category->id, 'frequency' => 'monthly', 'starts_on' => '2027-01-01']);
    expect($rent['card'])->toMatchArray(['title' => 'Repeats', 'summary' => 'Rent', 'amount' => ['amount' => 30000, 'currency' => 'EGP']])
        ->and(rows($rent['card']))->toBe(['For' => 'Rent', 'How often' => 'Every month', 'First time' => '2027-01-01', 'From' => 'Cash', 'Category' => $category->name, 'On the day' => 'Asks you first']);
    $item = confirm($this, $rent['id'])->assertOk()->assertContract()->json('data.card.link');
    expect($item['type'])->toBe('scheduled');
    $day = fn () => api($this)->getJson("/api/v1/scheduled-occurrences?filter[scheduled_item_id]={$item['id']}&filter[status]=open&limit=1")->json('data.0');

    $change = proposed($this, 'save_scheduled', ['scheduled_id' => $item['id'], 'amount' => '350', 'interval' => 2]);
    expect(rows($change['card']))->toMatchArray(['Amount' => [['amount' => 30000, 'currency' => 'EGP'], ['amount' => 35000, 'currency' => 'EGP']], 'How often' => ['Every month', 'Every 2 months']]);
    confirm($this, $change['id'])->assertOk();

    // Paid ahead, and a little more.
    $paid = proposed($this, 'settle_scheduled', ['day_id' => $day()['id'], 'amount' => '360']);
    expect($paid['card'])->toMatchArray(['title' => 'Paid', 'amount' => ['amount' => 36000, 'currency' => 'EGP']])
        ->and(rows($paid['card']))->toBe(['For' => 'Rent', 'From' => 'Cash', 'Date' => '2026-12-31'])
        ->and(($this->balance)())->toBe(100000);
    confirm($this, $paid['id'])->assertOk()->assertJsonPath('data.card.link.type', 'transaction');
    expect(($this->balance)())->toBe(64000);

    $next = $day();
    $skip = proposed($this, 'settle_scheduled', ['day_id' => $next['id'], 'skip' => true]);
    expect(rows($skip['card']))->toBe(['For' => 'Rent', 'Date' => $next['due_on']]);
    confirm($this, $skip['id'])->assertOk();
    expect($day()['id'])->not->toBe($next['id']);

    $pause = proposed($this, 'save_scheduled', ['scheduled_id' => $item['id'], 'is_paused' => true]);
    expect(rows($pause['card']))->toBe(['For' => 'Rent', 'Now' => ['Active', 'Paused']]);
    confirm($this, $pause['id'])->assertOk();

    $stop = proposed($this, 'delete_record', ['type' => 'scheduled', 'id' => $item['id']]);
    expect($stop['card'])->toMatchArray(['is_danger' => true, 'note' => 'What was recorded until now stays.']);
    confirm($this, $stop['id'])->assertOk();
    expect(api($this)->getJson('/api/v1/scheduled-items')->json('data'))->toBe([])->and(($this->balance)())->toBe(64000);
});

it('does not know what repeats when that is switched off', function () {
    Tenants::within($this->workspace, fn () => array_map(app(SwitchModule::class)->disable(...), ['planning', 'forecast', 'calendar', 'scheduled']), $this->owner);
    $this->claude->says('Shall I switch it on?');
    say($this, 'My rent is 300 every month');

    expect(array_column($this->claude->requests[0]['tools'], 'name'))->not->toContain('save_scheduled', 'settle_scheduled', 'list_scheduled')->toContain('switch_feature');
});

it('neither offers nor uses a feature that is paused for everybody', function () {
    Tenants::within($this->workspace, fn () => app(SwitchModule::class)->enable('scheduled'), $this->owner);
    $rent = ['kind' => 'recurring_expense', 'title' => 'Rent', 'amount' => '300', 'account_id' => $this->cash->id, 'frequency' => 'monthly', 'starts_on' => '2027-01-01'];
    $open = proposed($this, 'save_scheduled', $rent);
    ModulePause::query()->create(['module_key' => 'scheduled', 'message_en' => 'Back at noon', 'message_ar' => 'Back at noon', 'paused_at' => now()]);
    app(WorkspaceEntitlements::class)->forget();

    // It asks for the tool all the same, and for one that belongs to no feature.
    $asked = count($this->claude->requests);
    $this->claude->calls('list_scheduled')->calls('save_scheduled', $rent)->calls('delete_record', ['type' => 'scheduled', 'id' => $open['id']])->calls('list_features')->says('That is resting for now.');
    $message = say($this, 'My rent is 300 every month');
    expect($message['actions'])->toBe([])
        ->and(array_column($this->claude->requests[$asked]['tools'], 'name'))->not->toContain('save_scheduled', 'settle_scheduled', 'list_scheduled');
    foreach ([1, 2, 3] as $call) {
        expect($this->claude->toolResult($asked + $call))->toMatchArray(['code' => 'module_paused', 'message' => 'Back at noon']);
    }
    expect(collect($this->claude->toolResult($asked + 4))->firstWhere('key', 'scheduled'))->toMatchArray(['state' => 'unavailable', 'reason' => 'paused', 'message' => 'Back at noon']);

    // A card from before waits until it is back.
    confirm($this, $open['id'])->assertApiError(503, 'service_unavailable')->assertContract()->assertJsonPath('error.message', 'Back at noon');
    ModulePause::query()->delete();
    app(WorkspaceEntitlements::class)->forget();
    confirm($this, $open['id'])->assertOk();
});

it('can be paused itself', function () {
    ModulePause::query()->create(['module_key' => 'assistant', 'paused_at' => now()]);
    api($this)->postJson('/api/v1/assistant/conversations', ['text' => 'Hi'])->assertApiError(503, 'module_paused')->assertContract();
    api($this)->getJson('/api/v1/assistant/conversations')->assertApiError(503, 'module_paused')->assertContract();
    expect($this->claude->requests)->toBe([]);
});
