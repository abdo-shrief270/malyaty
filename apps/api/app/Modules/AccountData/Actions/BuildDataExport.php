<?php

namespace App\Modules\AccountData\Actions;

use App\Modules\AccountData\Models\DataExport;
use App\Modules\AccountData\Notifications\DataExportReady;
use App\Modules\AccountData\Support\Csv;
use App\Modules\AccountData\Support\StoredFiles;
use App\Modules\AccountData\Support\UserWorkspaces;
use App\Modules\AccountData\Support\WorkspaceExport;
use App\Modules\Auth\Models\User;
use App\Modules\Feedback\Models\FeedbackItem;
use App\Modules\Feedback\Models\FeedbackVote;
use App\Modules\Kernel\Support\WebLink;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\File;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Writes the copy of a user's data: a zip with a folder for each workspace, tables as CSV and the files as they were
 * uploaded, in the user's language. It is built in a folder of this machine and stored when it is whole.
 */
final class BuildDataExport
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly UserWorkspaces $workspaces,
        private readonly PermissionResolver $permissions,
        private readonly WorkspaceExport $workspaceExport,
        private readonly Filesystem $files,
    ) {}

    public function handle(DataExport $export): void
    {
        $user = $export->user;
        // The account was deleted while the copy waited its turn.
        if ($user === null) {
            $export->delete();

            return;
        }

        $folder = sys_get_temp_dir().'/export-'.$export->id.'-'.Str::random(16);
        $this->files->makeDirectory($folder.'/data', 0700, true);
        $locale = App::getLocale();
        try {
            App::setLocale($user->locale);
            $this->collect($user, $folder.'/data');
            $this->zip($folder.'/data', $folder.'/export.zip');
            $isKept = $this->store($export, $user, $folder.'/export.zip');
        } finally {
            App::setLocale($locale);
            $this->files->deleteDirectory($folder);
        }

        if ($isKept) {
            $user->notify(new DataExportReady(WebLink::to('/app/settings/data', $user->locale)));
        }
    }

    private function collect(User $user, string $folder): void
    {
        $this->files->put($folder.'/README.txt', "\u{FEFF}".__('account_data::export.readme', ['app' => (string) config('app.name'), 'date' => now()->toDateString()]));
        $this->profile($user, $folder);
        $this->feedback($user, $folder);

        $members = $this->workspaces->owned($user)->concat($this->workspaces->joined($user))->filter(fn (WorkspaceMember $member) => $member->isActive())->values();
        $csv = new Csv($folder.'/workspaces.csv', $this->headers(['folder', 'name', 'type', 'base_currency', 'owner', 'role', 'joined_at']));
        foreach ($members as $index => $member) {
            $workspace = $member->workspace;
            $isOwner = $workspace->owner_id === $user->id;
            $name = sprintf('%02d-%s', $index + 1, WorkspaceExport::safe(mb_substr($workspace->name, 0, 50)));
            $csv->add([$name, $workspace->name, $workspace->type, $workspace->base_currency, $isOwner, $member->role->key, $member->joined_at?->toDateString()]);
            $this->files->makeDirectory("{$folder}/{$name}", 0700);

            $this->context->runAs($workspace, function () use ($user, $member, $isOwner, $folder, $name): void {
                $this->context->actingAs($user->id, $member->role->key, $this->permissions->for($member->role));
                $this->workspaceExport->write($user, $isOwner, "{$folder}/{$name}");
            });
        }
        $csv->close();
    }

    private function profile(User $user, string $folder): void
    {
        $csv = new Csv($folder.'/profile.csv', $this->headers(['name', 'email', 'phone', 'locale', 'display_currency', 'timezone', 'registered_at', 'terms_version', 'terms_accepted_at']));
        $csv->add([
            $user->name, $user->email, $user->phone, $user->locale, $user->display_currency, $user->timezone,
            $user->created_at->toIso8601ZuluString(), $user->terms_version, $user->terms_accepted_at?->toIso8601ZuluString(),
        ]);
        $csv->close();

        $csv = new Csv($folder.'/devices.csv', $this->headers(['name', 'platform', 'last_seen_at', 'signed_out_at']));
        foreach ($user->devices()->orderBy('id')->lazy() as $device) {
            $csv->add([$device->name, $device->platform, $device->last_seen_at->toIso8601ZuluString(), $device->revoked_at?->toIso8601ZuluString()]);
        }
        $csv->close();
    }

    /** What they told us and what we answered, and the ideas of others they want too. */
    private function feedback(User $user, string $folder): void
    {
        $items = FeedbackItem::query()->where('user_id', $user->id)->orderBy('id')->get();
        if ($items->isNotEmpty()) {
            $csv = new Csv($folder.'/feedback.csv', $this->headers(['id', 'recorded_at', 'kind', 'title', 'text', 'status', 'answer', 'answered_at']));
            foreach ($items as $item) {
                $csv->add([
                    $item->id, $item->created_at->toIso8601ZuluString(), $item->kind, $item->title, $item->body,
                    $item->status, $item->answer, $item->answered_at?->toIso8601ZuluString(),
                ]);
            }
            $csv->close();
        }

        $votes = FeedbackVote::query()->where('user_id', $user->id)->with('item')->orderBy('id')->get();
        if ($votes->isNotEmpty()) {
            $csv = new Csv($folder.'/feedback_votes.csv', $this->headers(['id', 'title', 'recorded_at']));
            foreach ($votes as $vote) {
                // Not the words of somebody else that are not public any more.
                $isShown = $vote->item->is_public || $vote->item->user_id === $user->id;
                $csv->add([$vote->item_id, $isShown ? $vote->item->title : null, $vote->created_at->toIso8601ZuluString()]);
            }
            $csv->close();
        }
    }

    private function zip(string $folder, string $path): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Could not make the zip file of an export.');
        }
        foreach ($this->files->allFiles($folder) as $file) {
            $zip->addFile($file->getPathname(), $file->getRelativePathname(), flags: ZipArchive::FL_ENC_UTF_8);
        }
        if (! $zip->close()) {
            throw new RuntimeException('Could not make the zip file of an export.');
        }
    }

    /** @return bool false when nobody waits for it any more */
    private function store(DataExport $export, User $user, string $path): bool
    {
        $disk = (string) config('attachments.disk');
        $folder = config('account_data.directory').'/'.$user->id;
        $name = Str::random(40).'.zip';
        if (Storage::disk($disk)->putFileAs($folder, new File($path), $name) === false) {
            throw new RuntimeException("The disk [{$disk}] did not store an export.");
        }

        // Only if it is still wanted: the account may be gone by now, or another copy asked for, and the file must not outlive it.
        $isKept = DataExport::query()->whereKey($export->id)->whereHas('user')->update([
            'status' => DataExport::READY, 'disk' => $disk, 'path' => "{$folder}/{$name}", 'size' => (int) filesize($path),
            'ready_at' => now(), 'expires_at' => now()->addDays((int) config('account_data.export_days')),
        ]);
        if ($isKept === 0) {
            StoredFiles::delete($disk, "{$folder}/{$name}");
        }

        return $isKept === 1;
    }

    /**
     * @param  list<string>  $columns
     * @return list<string>
     */
    private function headers(array $columns): array
    {
        return array_map(fn (string $column): string => (string) __("account_data::export.columns.{$column}"), $columns);
    }
}
