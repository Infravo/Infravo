<?php

namespace App\Filament\Forms\Components;

use Closure;
use Filament\Forms\Components\Field;

/**
 * Checklist as a simple list: checkbox, directly editable title, drag-and-drop sorting and an input at the end
 * where Enter adds a new item. The state is a list of {id, title, is_completed}.
 */
class Checklist extends Field
{
    protected string $view = 'filament.forms.components.checklist';

    protected int|Closure $maxItems = 100;

    public function maxItems(int|Closure $maxItems): static
    {
        $this->maxItems = $maxItems;

        return $this;
    }

    public function getMaxItems(): int
    {
        return (int) $this->evaluate($this->maxItems);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->default([])->rule('array')->rule(fn (self $component): string => 'max:'.$component->getMaxItems());
    }
}
