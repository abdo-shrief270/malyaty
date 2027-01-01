<?php

namespace App\Modules\Notifications\Support;

use App\Modules\Auth\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * One kind of notification. The module it is about registers it in Support\NotificationTypes, see README.md.
 *
 * @template TSubject of Model
 */
final readonly class NotificationType
{
    /** @var Closure(list<string>, User): iterable<TSubject> */
    private Closure $load;

    /** @var Closure(TSubject, string, string): Said */
    private Closure $say;

    /** @var Closure(TSubject, string, string, User): bool */
    private Closure $isFor;

    /**
     * @param  string  $key  `<what>.<happened>`, such as `scheduled.due`
     * @param  string  $group  the row of the settings it is switched with; several kinds can share one
     * @param  string  $texts  the namespace of the lang files, where `notifications.groups.<group>` has `name` and `description`
     * @param  string  $subject  the morph map alias of what it is about
     * @param  string  $permission  the key without which nobody sees the subject
     * @param  Closure(list<string>, User): iterable<TSubject>  $load  the subjects with these ids that the user sees now, through `visibleTo`. The
     *                                                                 workspace is bound and the user acts in it
     * @param  Closure(TSubject, string, string): Said  $say  what it says, given the day it is about and the day it is read as (both Y-m-d)
     * @param  Closure(TSubject, string, string, User): bool  $isFor  whether to tell this user, given the day it is about and today. Asked when it is
     *                                                                made and again before it is sent: false when it is paid, moved or not theirs to act on
     * @param  string|null  $module  the module that has to be on; null for a core one
     * @param  list<string>  $alsoNeeds  keys a member needs on top to be told at all, such as those `isFor` asks for
     * @param  bool  $push  whether it goes to devices unless the member says otherwise. Email is always off at first
     * @param  Reminder|null  $reminder  when it is a day that comes or passes, and no event
     * @param  int|null  $days  how many days ahead it comes when that is not for the member to choose, for the description
     * @param  int  $order  the place of its group in the settings
     */
    public function __construct(
        public string $key,
        public string $group,
        public string $texts,
        public string $subject,
        public string $permission,
        Closure $load,
        Closure $say,
        Closure $isFor,
        public ?string $module = null,
        public array $alsoNeeds = [],
        public bool $push = true,
        public ?Reminder $reminder = null,
        public ?int $days = null,
        public int $order = 100,
    ) {
        $this->load = $load;
        $this->say = $say;
        $this->isFor = $isFor;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Model> by id
     */
    public function load(array $ids, User $user): array
    {
        $subjects = [];
        foreach ($ids === [] ? [] : ($this->load)($ids, $user) as $subject) {
            $subjects[(string) $subject->getKey()] = $subject;
        }

        return $subjects;
    }

    /** @param  Model  $subject  one that load() gave */
    public function say(Model $subject, string $on, string $day): Said
    {
        /** @var TSubject $subject */
        return ($this->say)($subject, $on, $day);
    }

    /** @param  Model  $subject  one that load() gave */
    public function isFor(Model $subject, string $on, string $today, User $user): bool
    {
        /** @var TSubject $subject */
        return ($this->isFor)($subject, $on, $today, $user);
    }
}
