<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LaBoiteACode\FilamentActivityTimeline\ActivityTimeline;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class ActivityTimelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_saved_spatie_five_changes_reach_the_timeline_without_rewriting_logs(): void
    {
        $user = User::factory()->create(['name' => 'Alter Name']);
        $this->actingAs($user);
        $user->update(['name' => 'Neuer Name']);
        $activity = Activity::forSubject($user)->forEvent('updated')->sole();
        $activity->update(['properties' => ['origin' => 'profile_edit']]);
        $activity->refresh();
        $storedChanges = $activity->getRawOriginal('attribute_changes');
        $storedProperties = $activity->getRawOriginal('properties');
        $count = Activity::count();
        $this->assertSame('Alter Name', $activity->attribute_changes['old']['name']);
        $this->assertSame('Neuer Name', $activity->attribute_changes['attributes']['name']);

        $page = ActivityTimeline::sources()->make('spatie')
            ->forRecord($user)->events(['updated'])->paginate(10);

        $this->assertCount(1, $page->entries);
        $entry = $page->entries[0];
        $this->assertSame($activity->id, $entry->id);
        $this->assertSame($user->id, $entry->causer?->getKey());
        $this->assertSame('Alter Name', $entry->changes()->oldValue('name'));
        $this->assertSame('Neuer Name', $entry->changes()->newValue('name'));
        $this->assertSame('profile_edit', $entry->properties['origin']);
        $this->assertArrayNotHasKey('password', $entry->changes()->new);

        $activity->refresh();
        $this->assertSame($storedChanges, $activity->getRawOriginal('attribute_changes'));
        $this->assertSame($storedProperties, $activity->getRawOriginal('properties'));
        $this->assertDatabaseCount('activity_log', $count);
    }

    public function test_record_and_event_filters_remain_scoped_across_cursor_pages(): void
    {
        $user = User::factory()->create(['name' => 'Ausgangsname']);
        $otherUser = User::factory()->create(['name' => 'Anderer Benutzer']);
        $user->update(['name' => 'Erste Änderung']);
        $user->update(['name' => 'Zweite Änderung']);
        $otherUser->update(['name' => 'Fremde Änderung']);
        $source = ActivityTimeline::sources()->make('spatie');
        $scoped = $source->forRecord($user)->events(['updated']);

        $first = $scoped->paginate(1);
        $this->assertCount(1, $first->entries);
        $this->assertTrue($first->hasMore);
        $this->assertNotNull($first->nextCursor);
        $this->assertSame($user->id, $first->entries[0]->subjectId);
        $this->assertSame('Zweite Änderung', $first->entries[0]->changes()->newValue('name'));

        $second = $scoped->paginate(1, $first->nextCursor);
        $this->assertCount(1, $second->entries);
        $this->assertFalse($second->hasMore);
        $this->assertSame($user->id, $second->entries[0]->subjectId);
        $this->assertSame('Erste Änderung', $second->entries[0]->changes()->newValue('name'));
        $this->assertNotSame($first->entries[0]->id, $second->entries[0]->id);

        $ascending = $scoped->latestFirst(false)->paginate(1);
        $this->assertSame('Erste Änderung', $ascending->entries[0]->changes()->newValue('name'));

        $other = $source->forRecord($otherUser)->events(['updated'])->paginate(1);
        $this->assertSame($otherUser->id, $other->entries[0]->subjectId);
        $this->assertSame('Fremde Änderung', $other->entries[0]->changes()->newValue('name'));
        $this->assertTrue($source->paginate(1)->isEmpty());
    }

    public function test_access_events_keep_their_payload_without_attribute_changes(): void
    {
        $user = User::factory()->create();
        $role = Role::factory()->create(['name' => 'panel_user']);
        $this->actingAs($user);
        $user->assignRole($role);

        $page = ActivityTimeline::sources()->make('spatie')
            ->forRecord($user)->events(['role_attached'])->paginate(10);

        $this->assertCount(1, $page->entries);
        $this->assertSame(['ids' => [$role->id]], $page->entries[0]->properties);
        $this->assertTrue($page->entries[0]->changes()->isEmpty());
    }
}
