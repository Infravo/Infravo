<?php

namespace App\Filament;

use App\Filament\Forms\Components\Checklist;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class TaskChecklist
{
    /**
     * @param  list<array{id?: int|string|null, title: string, is_completed: bool}>|null  $rows
     * @return list<array{id: string, title: string, is_completed: bool}>
     */
    public static function hydrate(?array $rows): array
    {
        return array_map(fn (array $row): array => [
            'id' => isset($row['id']) ? (string) $row['id'] : (string) Str::uuid(),
            'title' => (string) ($row['title'] ?? ''), 'is_completed' => (bool) ($row['is_completed'] ?? false),
        ], array_values($rows ?? []));
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $state
     * @return list<array{id: int|null, title: string, is_completed: bool}>
     */
    public static function dehydrate(Checklist $component, array $state): array
    {
        $rows = [];
        foreach ($state as $item) {
            $id = filter_var($item['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false && ! Str::isUuid((string) ($item['id'] ?? ''))) {
                throw ValidationException::withMessages([$component->getStatePath() => __('This checklist item has an invalid identifier.')]);
            }
            $title = trim((string) ($item['title'] ?? ''));
            if ($title === '' || mb_strlen($title) > 255) {
                throw ValidationException::withMessages([$component->getStatePath() => __('A checklist item needs a title of at most 255 characters.')]);
            }
            $rows[] = ['id' => $id === false ? null : $id, 'title' => $title, 'is_completed' => (bool) ($item['is_completed'] ?? false)];
        }

        return $rows;
    }
}
