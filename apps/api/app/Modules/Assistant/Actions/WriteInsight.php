<?php

namespace App\Modules\Assistant\Actions;

use App\Modules\Ai\Support\AiFailed;
use App\Modules\Ai\Support\AiGateway;
use App\Modules\Ai\Support\AiRequest;
use App\Modules\Ai\Support\SpokenMoney;
use App\Modules\Assistant\Models\Insight;
use App\Modules\Assistant\Support\CurrencyWords;
use App\Modules\Assistant\Support\Figures;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\InsightInstructions;
use App\Modules\Assistant\Support\Members;
use App\Modules\Assistant\Support\ModelView;
use App\Modules\Assistant\Support\MonthFacts;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Auth\Models\User;

/**
 * Claude looks at a month of the member and writes a line and a few points about it. It gets figures that our reports made, and
 * what it writes is kept only as far as every number in it is one of those.
 */
final class WriteInsight
{
    private const int MAX_POINTS = 4;

    /** Longer ones are left out: cut off, a number could become another one. */
    private const array LENGTHS = ['headline' => 300, 'title' => 80, 'text' => 400];

    public function __construct(
        private readonly AiGateway $claude,
        private readonly MonthFacts $facts,
        private readonly ModelView $view,
        private readonly SpokenMoney $money,
        private readonly CurrencyWords $currencies,
        private readonly Members $members,
        private readonly GiveUpInsight $giveUp,
    ) {}

    public function handle(string $askId, string $userId): void
    {
        try {
            $isMember = $this->members->actAs($userId, fn (User $user) => $this->write($askId, $user));
        } catch (AiFailed $e) {
            $this->giveUp->handle($askId, $e->reason);

            return;
        } catch (Refusal $e) {
            report($e);
            $isMember = false;
        }
        if (! $isMember) {
            $this->giveUp->handle($askId, AiFailed::UNAVAILABLE);
        }
    }

    /** The agreement can be taken back, and a member can leave, at any moment: looked at before anything is sent and before it is saved. */
    private function write(string $askId, User $user): void
    {
        $insight = $this->awaited($askId, $user->id);
        if ($insight === null) {
            return;
        }
        $workspace = $this->members->workspace();
        $facts = $this->facts->of(InnerApi::for($user, $workspace), $insight->month);
        if ($this->awaited($askId, $user->id) === null) {
            return;
        }

        $reply = $this->claude->ask(new AiRequest(
            'insight', $user->id, $workspace->id, InsightInstructions::SYSTEM,
            [['role' => 'user', 'content' => InsightInstructions::question($this->view->of($facts))]],
            schema: InsightInstructions::SCHEMA,
        ));
        $written = $this->checked($reply->json() ?? [], new Figures($facts, $this->money, $this->currencies));

        // One statement, so that nothing is saved for an ask that ended meanwhile.
        $this->awaited($askId, $user->id)?->newQuery()->awaited($askId)
            ->update([...$written, 'points' => json_encode($written['points']), 'status' => Insight::DONE, 'written_at' => now()]);
    }

    /**
     * Null when the agreement was taken back, which deletes the row, when it was given up on, or when it was asked for again.
     *
     * @throws AiFailed for somebody who is no member any more
     *
     * @phpstan-impure
     */
    private function awaited(string $askId, string $userId): ?Insight
    {
        if (! $this->members->isActive($userId)) {
            throw new AiFailed(AiFailed::UNAVAILABLE);
        }

        return Insight::query()->of($userId)->awaited($askId)->first();
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return array{headline: string, points: non-empty-list<array{tone: string, title: string, text: string, amount: array{amount: int, currency: string}|null}>}
     *
     * @throws AiFailed when nothing is left of it
     */
    private function checked(array $answer, Figures $figures): array
    {
        $text = function (mixed $value, string $field) use ($figures): ?string {
            $value = is_string($value) ? trim((string) preg_replace('/\s+/u', ' ', $value)) : '';

            return $value !== '' && mb_strlen($value) <= self::LENGTHS[$field] && $figures->allow($value) ? $value : null;
        };

        $points = [];
        foreach (is_array($answer['points'] ?? null) ? $answer['points'] : [] as $point) {
            [$title, $says] = is_array($point) ? [$text($point['title'] ?? null, 'title'), $text($point['text'] ?? null, 'text')] : [null, null];
            if ($title !== null && $says !== null && in_array($point['tone'] ?? null, Insight::TONES, true)) {
                $points[] = ['tone' => $point['tone'], 'title' => $title, 'text' => $says, 'amount' => $figures->find($point['amount'] ?? null)?->toArray()];
            }
        }
        if ($points === []) {
            throw new AiFailed(AiFailed::UNAVAILABLE);
        }

        return [
            'headline' => $text($answer['headline'] ?? null, 'headline') ?? (string) __('assistant::chat.insight_headline'),
            'points' => array_slice($points, 0, self::MAX_POINTS),
        ];
    }
}
