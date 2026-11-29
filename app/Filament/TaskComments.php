<?php

namespace App\Filament;

use App\Models\Task;
use App\Models\TaskComment;
use App\Models\User;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\RichEditor;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Concerns\RestrictsFileUploadsToSchemaComponents;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

class TaskComments extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions, RestrictsFileUploadsToSchemaComponents;
    use InteractsWithSchemas {
        updatedInteractsWithSchemas as private updatedCommentSchema;
    }

    #[Locked]
    public int $taskId;

    #[Locked]
    public int $visibleCount = 20;

    public mixed $body = '';

    public function mount(int $taskId): void
    {
        $this->taskId = $taskId;
        $this->authorizedTask();
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        $editor = RichEditor::make('body')->id($this->getId().'-comment-body')->label(__('New comment'))->hiddenLabel()
            ->placeholder(__('Write a comment …'))->minHeight('0')->fileAttachments(false)->floatingToolbars([])
            ->toolbarButtons([['bold', 'italic'], ['bulletList', 'orderedList'], ['undo', 'redo']])
            ->container($schema);

        foreach ($editor->getTools() as $tool) {
            $tool->extraAttributes(['tabindex' => 0]);
        }

        return $schema->components([$editor]);
    }

    public function updatedInteractsWithSchemas(string $statePath): void
    {
        if ($statePath === 'body' && is_string($this->body)) {
            $this->body = TaskComment::sanitizeRichBody($this->body);
        }
        $this->updatedCommentSchema($statePath);
    }

    public function addComment(): void
    {
        DB::transaction(function (): void {
            $task = $this->authorizedTask(lock: true);
            Gate::authorize('update', $task);
            $author = auth()->user();
            abort_unless($author instanceof User, 403);

            if (! is_string($this->body) && (! is_array($this->body) || ($this->body['type'] ?? null) !== 'doc' || ! $this->isValidDocumentNode($this->body))) {
                throw ValidationException::withMessages(['body' => __('Please enter a comment as text.')]);
            }
            if (strlen(is_string($this->body) ? $this->body : json_encode($this->body)) > 100000) {
                throw ValidationException::withMessages(['body' => __('The comment may contain at most 5,000 characters.')]);
            }
            $data = $this->form->getState();

            $comment = new TaskComment(['body' => $data['body']]);
            $comment->body_format = TaskComment::FORMAT_RICH;
            $comment->author()->associate($author);
            $comment->author_name = $author->name;
            $task->comments()->save($comment);

            activity('tasks')->performedOn($task)->causedBy($author)->event('comment_added')
                ->withProperties(['comment_id' => $comment->id])->log('Comment added');
        }, 3);

        $this->form->fill();
    }

    public function loadMore(): void
    {
        $this->authorizedTask();
        $this->visibleCount += 20;
    }

    private function isValidDocumentNode(mixed $node, int $depth = 0): bool
    {
        if ($depth > 16 || ! is_array($node) || ! in_array($node['type'] ?? null, ['doc', 'paragraph', 'text', 'hardBreak', 'bulletList', 'orderedList', 'listItem'], true)) {
            return false;
        }
        if (($node['type'] === 'text') && ! is_string($node['text'] ?? null)) {
            return false;
        }
        if (isset($node['marks']) && (! is_array($node['marks']) || ! array_is_list($node['marks']))) {
            return false;
        }
        foreach ($node['marks'] ?? [] as $mark) {
            if (! is_array($mark) || ! in_array($mark['type'] ?? null, ['bold', 'italic', 'underline', 'strike', 'code', 'link'], true)
                || (isset($mark['attrs']) && ! is_array($mark['attrs']))) {
                return false;
            }
        }
        if (! is_array($node['content'] ?? []) || ! array_is_list($node['content'] ?? [])) {
            return false;
        }
        foreach ($node['content'] ?? [] as $child) {
            if (! $this->isValidDocumentNode($child, $depth + 1)) {
                return false;
            }
        }

        return true;
    }

    private function authorizedTask(bool $lock = false): Task
    {
        $query = Task::query();
        if ($lock) {
            $query->lockForUpdate();
        }
        $task = $query->findOrFail($this->taskId);
        Gate::authorize('view', $task);

        return $task;
    }

    public function render(): View
    {
        $task = $this->authorizedTask();
        $comments = $task->comments()->with('author:id,name')->limit($this->visibleCount + 1)->get();

        return view('filament.components.task-comments', [
            'comments' => $comments->take($this->visibleCount),
            'hasMore' => $comments->count() > $this->visibleCount,
            'canComment' => Gate::allows('update', $task),
        ]);
    }
}
