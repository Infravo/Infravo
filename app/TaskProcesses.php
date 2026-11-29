<?php

namespace App;

use App\Models\Asset;
use App\Models\DeviceHandover;
use App\Models\DirectoryUser;
use App\Models\SoftwareInstallation;
use App\Models\SoftwareProduct;
use App\Models\Task;
use App\Models\TaskSubtask;
use App\Models\TaskTemplate;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Starts an onboarding or offboarding as a task with a checklist from a template; offboarding adds the person's devices and licenses. */
final class TaskProcesses
{
    private const int MAX_EXTRA_ITEMS = 40;

    public static function start(TaskTemplate $template, ?User $person, ?string $personName, CarbonImmutable $date): Task
    {
        Gate::authorize('create', Task::class);
        $name = $person?->name ?? trim((string) $personName);
        abort_if($name === '', 422);
        $assets = $template->kind === 'offboarding' && $person !== null && DomainAccess::canRead(Asset::class)
            ? Asset::query()->where('assigned_user_id', $person->id)->where('status', '!=', 'retired')->orderBy('asset_tag')->limit(self::MAX_EXTRA_ITEMS)->get() : collect();

        return self::build($template, $person?->id, $name, $person?->email, $assets, $date, true);
    }

    /**
     * Starts a process for an Active Directory account. Without a signed-in person (background sync) the permission checks are skipped.
     */
    public static function startForDirectoryUser(TaskTemplate $template, DirectoryUser $person, CarbonImmutable $date, bool $authorize = true): Task
    {
        if ($authorize) {
            Gate::authorize('create', Task::class);
        }
        $assets = $template->kind === 'offboarding' && (! $authorize || DomainAccess::canRead(Asset::class))
            ? $person->assignedAssets()->orderBy('asset_tag')->limit(self::MAX_EXTRA_ITEMS)->get() : collect();

        return self::build($template, $person->user_id, $person->display_name, $person->email ?? $person->user_principal_name, $assets, $date, $authorize);
    }

    /** @param Collection<int, Asset> $assets */
    private static function build(TaskTemplate $template, ?int $userId, string $name, ?string $email, Collection $assets, CarbonImmutable $date, bool $authorize): Task
    {
        return DB::transaction(function () use ($template, $userId, $name, $email, $assets, $date, $authorize): Task {
            $licensed = $assets->isEmpty() ? collect() : self::licensedProducts($assets->pluck('id')->all());
            $handover = $assets->isNotEmpty() && (! $authorize || Gate::allows('create', DeviceHandover::class)) ? self::returnHandover($userId, $name, $assets->all(), $date, $authorize) : null;
            $items = [
                ...$template->items,
                ...($handover === null ? [] : [__('Print return protocol :number, have it signed and upload the scan', ['number' => $handover->number])]),
                ...$assets->map(fn (Asset $asset): string => __('Take back and check device: :name (:tag)', ['name' => $asset->name, 'tag' => $asset->asset_tag]))->all(),
                ...$licensed->map(fn (SoftwareProduct $product): string => __('Release or reassign license: :product', ['product' => $product->name]))->all(),
            ];
            $task = new Task([
                'title' => mb_substr(__(':kind: :name', ['kind' => isset(TaskTemplate::KINDS[$template->kind]) ? __(TaskTemplate::KINDS[$template->kind]) : $template->name, 'name' => $name]), 0, 255),
                'description' => implode("\n", array_filter([
                    __('Template: :name', ['name' => $template->name]), $email !== null ? __('Person: :name (:email)', ['name' => $name, 'email' => $email]) : __('Person: :name', ['name' => $name]),
                    __('Effective date: :date', ['date' => Locales::date($date)]),
                    $assets->isNotEmpty() ? __('Assigned devices: :devices, licensed software: :software', ['devices' => $assets->count(), 'software' => $licensed->count()]) : null,
                    $handover === null ? null : __('Return protocol: :number', ['number' => $handover->number]),
                ])),
                'due_on' => $date->toDateString(),
                'priority' => 'normal',
            ]);
            $task->save();
            foreach (array_values($items) as $position => $title) {
                (new TaskSubtask(['task_id' => $task->id, 'title' => mb_substr($title, 0, 255), 'is_completed' => false, 'position' => $position]))->save();
            }
            $task->assets()->sync($assets->pluck('id')->all());

            return $task;
        });
    }

    /** @param list<Asset> $assets */
    private static function returnHandover(?int $userId, string $name, array $assets, CarbonImmutable $date, bool $authorize): DeviceHandover
    {
        $handover = new DeviceHandover(['kind' => 'return', 'user_id' => $userId, 'recipient_name' => $name, 'handed_over_on' => $date->toDateString()]);
        $handover->forceFill(['created_by_id' => auth()->id()])->save();
        $handover->syncAuthorizedAssets(array_map(fn (Asset $asset): int => $asset->id, $assets), $authorize);

        return $handover;
    }

    /**
     * @param  list<int>  $assetIds
     * @return Collection<int, SoftwareProduct>
     */
    private static function licensedProducts(array $assetIds)
    {
        $productIds = SoftwareInstallation::query()->whereHas('product.licenses')
            ->where(fn ($query) => $query->whereIn('asset_id', $assetIds)->orWhereHas('intuneDevice', fn ($device) => $device->whereIn('asset_id', $assetIds)))
            ->pluck('software_product_id')->unique();

        return SoftwareProduct::query()->whereIn('id', $productIds)->orderBy('name')->limit(self::MAX_EXTRA_ITEMS)->get();
    }
}
