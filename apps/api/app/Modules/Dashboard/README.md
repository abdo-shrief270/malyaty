# Dashboard

`GET /api/v1/dashboard` answers the data of every widget on the home screen of the acting member, so a client needs one
request for the screen. Contract: `/packages/contracts/openapi/dashboard.yaml`.

Which widgets there are, and in which order, comes from the capabilities (`CapabilitiesBuilder`): the module is on, the role
allows it, the member did not hide it. Nothing here decides that a second time. Each widget comes as `{ key, data }`.

## Adding a widget

No file of this module changes. In the module that owns the widget:

1. `module.php`: add `'dashboard'` to `requires`, and the widget with the permission that its data needs.

   ```php
   'widgets' => [['key' => 'safe_to_spend', 'size' => 'md', 'permission' => 'accounts.view']],
   ```

2. A class that makes the data. The container builds it for each request.

   ```php
   final class SafeToSpendWidget implements WidgetSource
   {
       public function __construct(private readonly WorkspaceContext $context, private readonly SafeToSpend $safeToSpend) {}

       public function data(): mixed
       {
           return SafeToSpendResource::make($this->safeToSpend->for((string) $this->context->userId()));
       }
   }
   ```

3. Register it in `boot()` of the service provider. Not in `register()`: the registry may not be there yet.

   ```php
   $this->app->make(WidgetSources::class)->register('safe_to_spend', SafeToSpendWidget::class);
   ```

4. Describe the data as a schema in the contract of the module, and name the schema in the list at the top of `dashboard.yaml`.

## Rules for a source

- It is only asked when the member has the widget, so it checks no permission. It still reads through `visibleTo`: the member
  is `WorkspaceContext::userId()`.
- It contains no rules of its own: it calls what the endpoints of the module call, and answers in their shape.
- It must be fast on 50,000 transactions, as all widgets of a member are made in one request.
- It caches nothing that is not kept per member.
- It only reads. Each source runs in a database transaction that is always rolled back, so that one that fails in the middle or
  leaves a transaction open does no harm to the next.
- It answers `data` even when there is nothing yet, such as an empty list. Null means that there is no data to be had.

A widget without a source has `data: null`, and the client loads it itself. One whose source fails has it too: the failure
goes to the log with the key of the widget, and the others are shown all the same.

`account_balances`, `dues_receivable`, `dues_payable` and `recent_transactions` are registered here, because Accounts, Contacts
and Transactions are below this module and cannot depend on it. The first and the last answer what
`GET /accounts?filter[is_archived]=false` and `GET /transactions?limit=5` answer, the other two have the totals of `GET /dues`.
