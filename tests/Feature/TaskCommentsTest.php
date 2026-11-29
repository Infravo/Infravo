<?php

namespace Tests\Feature;

use App\Filament\Resources\Tasks\Pages\CreateTask;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Filament\Resources\Tasks\Pages\ViewTask;
use App\Filament\TaskComments;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\TaskLink;
use App\Models\TaskSubtask;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class TaskCommentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    private function user(array $actions = ['ViewAny', 'View', 'Create', 'Update']): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach ($actions as $action) {
            $user->givePermissionTo(Permission::findOrCreate($action.':Task', 'web'));
        }
        $this->actingAs($user);

        return $user;
    }

    public function test_comments_use_the_authenticated_author_and_do_not_change_task_fields_or_version(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 13)->setTime(9, 0));
        $user = $this->user();
        $task = Task::factory()->create();
        $foreign = Task::factory()->create();
        $impostor = User::factory()->create();
        $before = $task->fresh()->getAttributes();

        Livewire::test(TaskComments::class, ['taskId' => $task->id])->fillForm(['body' => '<p>Erste Zeile<br>Zweite Zeile</p>'])
            ->call('addComment', ['task_id' => $foreign->id, 'author_id' => $impostor->id, 'author_name' => 'Manipuliert'])
            ->assertHasNoErrors()->assertFormSet(['body' => '<p></p>'])->assertSee($user->name)->assertSee('13 Oct 2026, 11:00');

        $comment = $task->comments()->sole();
        $this->assertSame('<p>Erste Zeile<br />Zweite Zeile</p>', $comment->body);
        $this->assertSame(TaskComment::FORMAT_RICH, $comment->body_format);
        $this->assertTrue($comment->author->is($user));
        $this->assertSame($user->name, $comment->author_name);
        $this->assertSame('2026-10-13 09:00:00', $comment->created_at->format('Y-m-d H:i:s'));
        $this->assertSame($before, $task->fresh()->getAttributes());
        $this->assertDatabaseCount('task_comments', 1);
        $this->assertSame(0, $foreign->comments()->count());
        $audit = Activity::query()->where('event', 'comment_added')->sole();
        $this->assertTrue($audit->subject->is($task));
        $this->assertTrue($audit->causer->is($user));
        $this->assertSame($comment->id, $audit->properties->get('comment_id'));
        $this->assertFalse($audit->properties->has('body'));
    }

    #[DataProvider('invalidComments')]
    public function test_invalid_comments_show_a_message_without_writing(mixed $body, string $message): void
    {
        $this->user();
        $task = Task::factory()->create();

        Livewire::test(TaskComments::class, ['taskId' => $task->id])->set('body', $body)->call('addComment')
            ->assertHasErrors('body')->assertSee($message);

        $this->assertDatabaseCount('task_comments', 0);
        $this->assertSame(0, Activity::query()->where('event', 'comment_added')->count());
        $this->assertSame(0, $task->fresh()->details_version);
    }

    public static function invalidComments(): array
    {
        return [
            'empty' => ['', 'Please enter a comment.'],
            'only whitespace' => [" \n\t ", 'Please enter a comment.'],
            'empty HTML' => ['<p></p>', 'Please enter a comment.'],
            'line breaks only' => ['<p><br></p><p><br></p>', 'Please enter a comment.'],
            'invisible characters' => ['<p>&nbsp; &#8203;</p>', 'Please enter a comment.'],
            'script only' => ['<script>alert(1)</script>', 'Please enter a comment.'],
            'image only' => ['<p><img src="https://example.test/private.png"></p>', 'Please enter a comment.'],
            'empty native document' => [['type' => 'doc', 'content' => [['type' => 'paragraph']]], 'Please enter a comment.'],
            'too long' => ['<p><strong>'.str_repeat('a', 5001).'</strong></p>', 'The comment may contain at most 5,000 characters.'],
            'array instead of text' => [['body' => 'Manipuliert'], 'Please enter a comment as text.'],
            'malformed native text' => [['type' => 'doc', 'content' => [['type' => 'text', 'text' => []]]], 'Please enter a comment as text.'],
        ];
    }

    public function test_comments_show_newest_first_with_stable_order_and_load_older_entries(): void
    {
        $this->freezeTime();
        $user = $this->user();
        $task = Task::factory()->create();
        TaskComment::factory()->for($task)->for($user, 'author')->count(21)
            ->sequence(fn ($sequence): array => ['body' => sprintf('Kommentar %02d', $sequence->index + 1)])->create();
        TaskComment::factory()->for($user, 'author')->create(['body' => 'Fremder Kommentar']);

        Livewire::test(TaskComments::class, ['taskId' => $task->id])->assertOk()
            ->assertSeeInOrder(['Kommentar 21', 'Kommentar 20', 'Kommentar 02'])->assertDontSee('Kommentar 01')
            ->assertDontSee('Fremder Kommentar')->assertSee('Load older comments')
            ->call('loadMore')->assertSeeInOrder(['Kommentar 21', 'Kommentar 02', 'Kommentar 01'])
            ->assertDontSee('Load older comments');
    }

    public function test_guest_cannot_mount_the_comment_component(): void
    {
        $task = Task::factory()->create();

        Livewire::test(TaskComments::class, ['taskId' => $task->id])->assertForbidden();

        $this->assertDatabaseCount('task_comments', 0);
    }

    public function test_reader_can_read_comments_but_cannot_add_one_even_through_a_direct_call(): void
    {
        $user = $this->user(['ViewAny', 'View']);
        $task = Task::factory()->create();
        TaskComment::factory()->for($task)->for($user, 'author')->create(['body' => 'Lesbarer Kommentar']);

        Livewire::test(TaskComments::class, ['taskId' => $task->id])->assertOk()->assertSee('Lesbarer Kommentar')
            ->assertDontSee('Post comment')->assertDontSee('Write a comment')
            ->set('body', 'Nicht erlaubt')->call('addComment')->assertForbidden();

        $this->assertDatabaseCount('task_comments', 1);
        $this->assertSame(0, Activity::query()->where('event', 'comment_added')->count());
        $this->get('/infravo/tasks/'.$task->id)->assertOk()->assertSee('Lesbarer Kommentar')->assertDontSee('Post comment');
    }

    public function test_hidden_task_cannot_be_opened_by_forging_its_comment_component_id(): void
    {
        $this->user();
        $task = Task::factory()->create();
        TaskComment::factory()->for($task)->create(['body' => 'Vertraulicher Kommentar']);
        Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'view'
            && ($arguments[0] ?? null) instanceof Task && $arguments[0]->is($task) ? false : null);

        Livewire::test(TaskComments::class, ['taskId' => $task->id])->assertForbidden()->assertDontSee('Vertraulicher Kommentar');

        $this->assertDatabaseCount('task_comments', 1);
    }

    public function test_a_mounted_comment_component_cannot_be_rebound_to_another_task(): void
    {
        $this->user();
        $task = Task::factory()->create();
        $other = Task::factory()->create();
        $component = Livewire::test(TaskComments::class, ['taskId' => $task->id])->set('body', 'Manipuliert');

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $component->set('taskId', $other->id);
    }

    public function test_revoked_update_permission_is_rechecked_before_posting(): void
    {
        $user = $this->user();
        $task = Task::factory()->create();
        $component = Livewire::test(TaskComments::class, ['taskId' => $task->id])->set('body', 'Nicht speichern');
        $user->revokePermissionTo('Update:Task');

        $component->call('addComment')->assertForbidden();

        $this->assertDatabaseCount('task_comments', 0);
        $this->assertSame(0, Activity::query()->where('event', 'comment_added')->count());
    }

    public function test_revoked_view_permission_is_rechecked_before_loading_history(): void
    {
        $user = $this->user();
        $task = Task::factory()->create();
        $component = Livewire::test(TaskComments::class, ['taskId' => $task->id]);
        $user->revokePermissionTo('View:Task');

        $component->call('loadMore')->assertForbidden();
    }

    public function test_a_deleted_task_cannot_receive_a_comment(): void
    {
        $this->user();
        $task = Task::factory()->create();
        $component = Livewire::test(TaskComments::class, ['taskId' => $task->id])->set('body', 'Zu spät');
        $task->delete();

        $component->call('addComment')->assertNotFound();

        $this->assertDatabaseCount('task_comments', 0);
        $this->assertSame(0, Activity::query()->where('event', 'comment_added')->count());
    }

    public function test_comment_text_and_author_are_escaped_in_the_component_and_task_details(): void
    {
        $user = $this->user();
        $user->update(['name' => '<img src=x onerror=alert(1)>']);
        $task = Task::factory()->create();
        $body = "<script>alert(2)</script>\nZweite Zeile";

        TaskComment::factory()->for($task)->for($user, 'author')->create(['body' => $body]);
        Livewire::test(TaskComments::class, ['taskId' => $task->id])->assertOk()
            ->assertSee('<script>alert(2)</script>')->assertDontSee('<script>alert(2)</script>', false)
            ->assertSee($user->name)->assertDontSee($user->name, false);

        $this->get('/infravo/tasks/'.$task->id)->assertOk()->assertSee($body)->assertDontSee($body, false)
            ->assertSee($user->name)->assertDontSee($user->name, false);
    }

    public function test_rich_comments_keep_formatting_and_remove_unsafe_html_before_storage_and_display(): void
    {
        $this->user();
        $task = Task::factory()->create();
        $body = '<p style="position:fixed" onclick="alert(1)"><strong>Freigabe</strong> <em>erteilt</em></p>'
            .'<ul><li>Backup prüfen</li></ul><script>alert(2)</script><img src="https://example.test/track" onerror="alert(3)">'
            .'<a href="javascript:alert(4)">Lesbarer Text</a>';

        Livewire::test(TaskComments::class, ['taskId' => $task->id])->set('body', $body)->call('addComment')
            ->assertHasNoErrors()->assertSee('<strong>Freigabe</strong>', false)->assertSee('<em>erteilt</em>', false)
            ->assertSee('<ul><li>Backup prüfen</li></ul>', false)->assertSee('Lesbarer Text')
            ->assertDontSee('position:fixed')->assertDontSee('onclick=')->assertDontSee('javascript:')->assertDontSee('example.test/track');

        $comment = $task->comments()->sole();
        $this->assertSame('rich', $comment->body_format);
        $this->assertStringContainsString('<strong>Freigabe</strong>', $comment->body);
        $this->assertStringNotContainsString('<script', $comment->body);
        $this->assertStringNotContainsString('<img', $comment->body);
        $this->assertStringNotContainsString('style=', $comment->body);
        $this->assertStringNotContainsString('href=', $comment->body);
    }

    public function test_native_editor_document_saves_formatted_text(): void
    {
        $this->user();
        $task = Task::factory()->create();
        $document = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'Bereit', 'marks' => [['type' => 'bold']]],
                ['type' => 'hardBreak'],
                ['type' => 'text', 'text' => 'Weiter geht es'],
            ]],
        ]];

        Livewire::test(TaskComments::class, ['taskId' => $task->id])->set('body', $document)->call('addComment')
            ->assertHasNoErrors()->assertFormSet(['body' => '<p></p>'])->assertSee('<strong>Bereit</strong>', false);

        $this->assertDatabaseHas('task_comments', ['task_id' => $task->id, 'body_format' => 'rich',
            'body' => '<p><strong>Bereit</strong><br />Weiter geht es</p>']);
    }

    public function test_maximum_length_counts_text_instead_of_formatting_markup(): void
    {
        $this->user();
        $task = Task::factory()->create();
        $body = '<p><strong>'.str_repeat('ä', 5000).'</strong></p>';

        Livewire::test(TaskComments::class, ['taskId' => $task->id])->fillForm(['body' => $body])->call('addComment')->assertHasNoErrors();

        $this->assertDatabaseHas('task_comments', ['task_id' => $task->id, 'body' => $body, 'body_format' => 'rich']);
    }

    public function test_legacy_plain_text_keeps_literal_html_characters_and_line_breaks(): void
    {
        $this->user();
        $task = Task::factory()->create();
        $body = "Wert < 5 & > 1\n<strong>Wörtlicher Text</strong>";
        $comment = TaskComment::factory()->for($task)->create(['body' => $body]);

        Livewire::test(TaskComments::class, ['taskId' => $task->id])->assertOk()->assertSee($body)
            ->assertDontSee('<strong>Wörtlicher Text</strong>', false);
        $this->get('/infravo/tasks/'.$task->id)->assertOk()->assertSee($body)->assertDontSee('<strong>Wörtlicher Text</strong>', false);

        $this->assertSame($body, $comment->fresh()->body);
        $this->assertSame('plain', $comment->fresh()->body_format);
    }

    public function test_rich_comment_output_is_sanitized_even_if_storage_was_modified_outside_the_model(): void
    {
        $this->user();
        $task = Task::factory()->create();
        $comment = TaskComment::factory()->richText()->for($task)->create();
        DB::table('task_comments')->where('id', $comment->id)->update([
            'body' => '<p><strong>Sicher lesbar</strong><script>alert(9)</script><img src="x" onerror="alert(8)"></p>',
        ]);

        $this->get('/infravo/tasks/'.$task->id)->assertOk()->assertSee('<strong>Sicher lesbar</strong>', false)
            ->assertDontSee('<script>alert(9)</script>', false)->assertDontSee('onerror="alert(8)"', false);
    }

    public function test_posting_a_comment_preserves_pending_task_changes_and_does_not_make_the_edit_stale(): void
    {
        $this->user();
        $task = Task::factory()->create(['title' => 'Original', 'description' => '<p>Originaltext</p>']);
        $point = TaskSubtask::factory()->for($task)->create(['title' => 'Originalpunkt']);
        $other = Task::factory()->create();
        TaskLink::factory()->create(['source_id' => $task->id, 'target_id' => $other->id]);
        $before = $task->fresh()->getAttributes();
        $editor = Livewire::test(ListTasks::class)->call('mountAction', 'edit', [], ['recordKey' => (string) $task->id])
            ->fillForm(['title' => 'Entwurf', 'description' => '<p>Entwurfstext</p>', 'status' => 'in_progress',
                'subtasks' => [['id' => (string) $point->id, 'title' => 'Entwurfspunkt', 'is_completed' => true]], 'links' => []]);

        Livewire::test(TaskComments::class, ['taskId' => $task->id])->set('body', 'Unabhängig gespeichert')->call('addComment')->assertHasNoErrors();

        $this->assertSame($before, $task->fresh()->getAttributes());
        $this->assertDatabaseHas('task_subtasks', ['id' => $point->id, 'title' => 'Originalpunkt', 'is_completed' => false]);
        $this->assertDatabaseCount('task_links', 1);
        $editor->assertFormSet(['title' => 'Entwurf', 'description' => '<p>Entwurfstext</p>'], $editor->instance()->getMountedActionSchemaName())
            ->callMountedAction()->assertHasNoFormErrors();
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'title' => 'Entwurf', 'description' => '<p>Entwurfstext</p>', 'status' => 'in_progress']);
        $this->assertDatabaseHas('task_subtasks', ['id' => $point->id, 'title' => 'Entwurfspunkt', 'is_completed' => true]);
        $this->assertDatabaseCount('task_links', 0);
        $this->assertDatabaseHas('task_comments', ['task_id' => $task->id, 'body' => '<p>Unabhängig gespeichert</p>', 'body_format' => 'rich']);
    }

    public function test_cancelling_task_edits_keeps_sent_comments_and_discards_unsent_comment_text(): void
    {
        $this->user();
        $task = Task::factory()->create(['title' => 'Original']);
        $editor = Livewire::test(ListTasks::class)->call('mountAction', 'edit', [], ['recordKey' => (string) $task->id])
            ->fillForm(['title' => 'Nicht speichern']);
        Livewire::test(TaskComments::class, ['taskId' => $task->id])->set('body', 'Gesendeter Kommentar')->call('addComment')
            ->assertHasNoErrors()->set('body', 'Ungesendeter Kommentar');

        $editor->unmountAction()->assertActionNotMounted();

        $this->assertSame('Original', $task->fresh()->title);
        $this->assertSame(0, $task->fresh()->details_version);
        $this->assertDatabaseCount('task_comments', 1);
        Livewire::test(TaskComments::class, ['taskId' => $task->id])->assertFormSet(['body' => '<p></p>'])
            ->assertSee('Gesendeter Kommentar')->assertDontSee('Ungesendeter Kommentar');
    }

    public function test_existing_task_forms_and_details_embed_comments_but_new_tasks_and_cards_do_not(): void
    {
        $this->user();
        $task = Task::factory()->create();
        TaskComment::factory()->for($task)->create(['body' => 'Nur in der geöffneten Aufgabe']);

        Livewire::test(ListTasks::class)->assertOk()->assertDontSee('Nur in der geöffneten Aufgabe')
            ->call('mountAction', 'edit', [], ['recordKey' => (string) $task->id])->assertSeeLivewire(TaskComments::class)
            ->assertMountedActionModalSee('Nur in der geöffneten Aufgabe');
        Livewire::test(EditTask::class, ['record' => $task->id])->assertOk()->assertSeeLivewire(TaskComments::class);
        Livewire::test(CreateTask::class)->assertOk()->assertDontSee('Post comment')->assertDontSee('No comments yet');
        $this->get('/infravo/tasks/'.$task->id)->assertOk()->assertSee('Nur in der geöffneten Aufgabe');
    }

    public function test_comments_keep_the_author_name_after_the_author_is_deleted(): void
    {
        $author = $this->user();
        $author->update(['name' => 'Émilie Müller']);
        $task = Task::factory()->create();
        Livewire::test(TaskComments::class, ['taskId' => $task->id])->set('body', 'Bleibt lesbar')->call('addComment')->assertHasNoErrors();
        $comment = $task->comments()->sole();
        $this->user(['ViewAny', 'View']);

        $author->delete();

        $this->assertNull($comment->fresh()->author_id);
        Livewire::test(TaskComments::class, ['taskId' => $task->id])->assertOk()->assertSee($author->name)->assertSee('Bleibt lesbar');
        $svg = base64_decode(substr($comment->fresh()->authorAvatarUrl(), strlen('data:image/svg+xml;base64,')));
        $this->assertStringContainsString('>ÉM</text>', $svg);
    }

    public function test_details_and_a_simultaneous_edit_modal_keep_distinct_comment_components(): void
    {
        $this->user();
        $task = Task::factory()->create();
        TaskComment::factory()->for($task)->create(['body' => 'Kommentar in beiden Bereichen']);

        Livewire::test(ViewTask::class, ['record' => $task->id])->assertOk()->assertSee('Kommentar in beiden Bereichen')
            ->mountAction('edit')->assertActionMounted('edit')->assertMountedActionModalSee('Kommentar in beiden Bereichen')
            ->assertMountedActionModalSee('Post comment');
    }

    public function test_deleting_a_task_cascades_only_its_own_comments(): void
    {
        $this->user();
        $task = Task::factory()->create();
        $comment = TaskComment::factory()->for($task)->create();
        $other = TaskComment::factory()->create();

        $task->delete();

        $this->assertModelMissing($comment);
        $this->assertModelExists($other);
    }

    public function test_failed_comment_storage_rolls_back_the_insert_and_audit(): void
    {
        $this->user();
        $task = Task::factory()->create();
        $component = Livewire::test(TaskComments::class, ['taskId' => $task->id])->set('body', 'Wird zurückgerollt');
        TaskComment::created(static function (): void {
            throw new RuntimeException('Speichern unterbrochen');
        });

        $this->expectException(RuntimeException::class);
        try {
            $component->call('addComment');
        } finally {
            $this->assertDatabaseCount('task_comments', 0);
            $this->assertSame(0, Activity::query()->where('event', 'comment_added')->count());
        }
    }
}
