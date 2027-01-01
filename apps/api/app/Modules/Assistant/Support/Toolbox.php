<?php

namespace App\Modules\Assistant\Support;

use App\Modules\Assistant\Tools;
use App\Modules\Assistant\Tools\ReadTool;
use App\Modules\Assistant\Tools\Tool;
use App\Modules\Assistant\Tools\WriteTool;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Tenancy\WorkspaceContext;

/** Every tool, always in this order: Claude's cache holds them as long as nothing about them changes. */
final class Toolbox
{
    /** @var list<class-string<Tool>> */
    private const array TOOLS = [
        Tools\FindTransactions::class, Tools\MoneyReport::class, Tools\ListContacts::class, Tools\ListDues::class, Tools\ListScheduled::class, Tools\ListProjects::class, Tools\ListInvoices::class, Tools\ListTime::class,
        Tools\ListFeatures::class,
        Tools\ListLoans::class, Tools\ListSharedExpenses::class,
        Tools\RecordTransaction::class, Tools\RecordTransfer::class, Tools\ChangeTransaction::class, Tools\RemoveTransaction::class,
        Tools\CreateAccount::class, Tools\ChangeAccount::class, Tools\CorrectBalance::class,
        Tools\SaveCategory::class, Tools\SaveContact::class, Tools\SaveDue::class, Tools\SettleDue::class, Tools\SaveScheduled::class, Tools\SettleScheduled::class,
        Tools\SaveProject::class, Tools\SaveStages::class, Tools\SaveTime::class, Tools\SaveInvoice::class, Tools\SendInvoice::class, Tools\PayInvoice::class, Tools\CancelInvoice::class, Tools\DeleteRecord::class,
        Tools\ListBudgets::class, Tools\SaveBudgets::class, Tools\ListGoals::class, Tools\SaveGoal::class, Tools\PutAside::class,
        Tools\SaveLoan::class, Tools\SplitExpense::class,
        Tools\SavePlan::class, Tools\ListCreditCards::class, Tools\SaveCreditCard::class, Tools\RecordCreditCardFee::class, Tools\AddCreditCardReward::class,
        Tools\ListAssets::class, Tools\SaveAsset::class, Tools\LogAsset::class, Tools\SaveAssetReminder::class,
        Tools\ShowWorth::class, Tools\SaveHolding::class, Tools\ShowZakat::class, Tools\SaveZakat::class, Tools\PayZakat::class,
        Tools\LookAhead::class, Tools\WhatIsComing::class, Tools\WhatIf::class, Tools\SaveScenario::class,
        Tools\SwitchFeature::class, Tools\ChangeSettings::class,
        Tools\ShowAnswer::class,
    ];

    /** @var array<string, Tool> */
    private array $tools = [];

    public function __construct(private readonly WorkspaceContext $context, private readonly WorkspaceEntitlements $entitlements)
    {
        foreach (self::TOOLS as $class) {
            $tool = new $class;
            $this->tools[$tool->name()] = $tool;
        }
    }

    /** @return list<array{name: string, description: string, inputSchema: array<string, mixed>}> for the acting member */
    public function definitions(): array
    {
        return array_values(array_map($this->definition(...), array_filter($this->tools, fn (Tool $tool) => $tool->isOffered($this->context, $this->entitlements))));
    }

    /** @return array{name: string, description: string, inputSchema: array<string, mixed>} */
    private function definition(Tool $tool): array
    {
        $definition = $tool->definition();
        foreach ($tool->fieldsOfModules() as $field => $module) {
            if (! $this->entitlements->enabled($module) || $this->entitlements->pausedMessage($module) !== null || ! $this->context->can("{$module}.view")) {
                unset($definition['inputSchema']['properties'][$field]);
            }
        }

        return $definition;
    }

    public function reader(string $name): ?ReadTool
    {
        $tool = $this->tools[$name] ?? null;

        return $tool instanceof ReadTool ? $tool : null;
    }

    public function writer(string $name): ?WriteTool
    {
        $tool = $this->tools[$name] ?? null;

        return $tool instanceof WriteTool ? $tool : null;
    }
}
