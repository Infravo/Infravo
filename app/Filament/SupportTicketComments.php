<?php

namespace App\Filament;

use App\Models\SupportTicket;
use App\Models\SupportTicketComment;
use App\Models\User;
use App\SupportAccess;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Forms\Components\RichEditor;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Concerns\RestrictsFileUploadsToSchemaComponents;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

class SupportTicketComments extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions, RestrictsFileUploadsToSchemaComponents;
    use InteractsWithSchemas {
        updatedInteractsWithSchemas as private updatedCommentSchema;
    }

    #[Locked]
    public int $ticketId;

    #[Locked]
    public int $visibleCount = 20;

    public mixed $body = '';

    public function mount(int $ticketId): void
    {
        $this->ticketId = $ticketId;
        $this->authorizedTicket();
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        $editor = RichEditor::make('body')->id($this->getId().'-comment-body')->label(__('New message'))->hiddenLabel()
            ->placeholder(__('Write a message …'))->minHeight('0')->fileAttachments(false)->floatingToolbars([])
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
            $this->body = SupportTicketComment::sanitizeRichBody($this->body);
        }
        $this->updatedCommentSchema($statePath);
    }

    public function addComment(): void
    {
        DB::transaction(function (): void {
            $ticket = $this->authorizedTicket(lock: true);
            Gate::authorize('comment', $ticket);
            $author = auth()->user();
            abort_unless($author instanceof User, 403);

            if (! is_string($this->body) && (! is_array($this->body) || ($this->body['type'] ?? null) !== 'doc' || ! $this->isValidDocumentNode($this->body))) {
                throw ValidationException::withMessages(['body' => __('Please enter a message as text.')]);
            }
            if (strlen(is_string($this->body) ? $this->body : json_encode($this->body)) > 100000) {
                throw ValidationException::withMessages(['body' => __('The message may contain at most 5,000 characters.')]);
            }
            $data = $this->form->getState();

            $comment = new SupportTicketComment(['body' => $data['body']]);
            $comment->is_agent = SupportAccess::canManage($author);
            $comment->author()->associate($author);
            $comment->author_name = $author->name;
            $ticket->comments()->save($comment);

        }, 3);

        $this->form->fill();
    }

    public function loadMore(): void
    {
        $this->authorizedTicket();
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

    private function authorizedTicket(bool $lock = false): SupportTicket
    {
        $query = SupportTicket::query();
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        if (Filament::getCurrentPanel()?->getId() === 'support' || ! SupportAccess::canReadAll($user)) {
            $query->where(function (Builder $scope) use ($user): void {
                $scope->where('requester_id', $user->id);
                if (SupportAccess::isApprover($user)) {
                    $scope->orWhere(fn (Builder $approvals): Builder => SupportAccess::approvalQuery($approvals, $user));
                }
            });
        }
        if ($lock) {
            $query->lockForUpdate();
        }
        $ticket = $query->findOrFail($this->ticketId);
        Gate::authorize('view', $ticket);

        return $ticket;
    }

    public function render(): View
    {
        $ticket = $this->authorizedTicket();
        $comments = $ticket->comments()->with('author:id,name')->limit($this->visibleCount + 1)->get();

        return view('filament.components.support-ticket-comments', [
            'comments' => $comments->take($this->visibleCount),
            'hasMore' => $comments->count() > $this->visibleCount,
            'canComment' => Gate::allows('comment', $ticket),
        ]);
    }
}
