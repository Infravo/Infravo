@use('App\Locales')

@php
    $examples = [
        'software' => [
            'icon' => 'shield-check',
            'question' => __('Does this vulnerability affect us?'),
            'answer' => __('Infravo compares security advisories with your software inventory.'),
            'detail' => __('See which devices have the affected version installed.'),
            'area' => __('Vulnerabilities'),
            'title' => __('PDF reader'),
            'subtitle' => __('Version check across :count devices', ['count' => Locales::number(3)]),
            'columns' => [__('Device'), __('Version'), __('Status')],
            'rows' => [
                ['computer-desktop', 'NB-104', '4.1.2', __('Affected'), 'alert'],
                ['computer-desktop', 'PC-028', '4.3.0', __('Not affected'), 'fine'],
                ['computer-desktop', 'NB-112', '4.1.2', __('Affected'), 'alert'],
            ],
        ],
        'handover' => [
            'icon' => 'user-minus',
            'question' => __('What does Lea need to return?'),
            'answer' => __('When Lea leaves the team, Infravo adds her devices and software licenses to your checklist.'),
            'detail' => __('You can see what to collect or reassign.'),
            'area' => __('Tasks'),
            'title' => __('Offboarding Lea Koch'),
            'subtitle' => __('Equipment and software'),
            'columns' => [__('Item'), __('Type'), __('Task')],
            'rows' => [
                ['computer-desktop', 'NB-104', __('Device'), __('Collect'), 'alert'],
                ['computer-desktop', 'MON-013', __('Device'), __('Collect'), 'alert'],
                ['key', __('PDF reader'), __('License'), __('Release seat'), 'neutral'],
            ],
        ],
        'deadlines' => [
            'icon' => 'calendar',
            'question' => __('When do we have to give notice?'),
            'answer' => __('The calendar shows the notice deadlines for your contracts.'),
            'detail' => __('Subscribe to the calendar in Outlook and get email reminders.'),
            'area' => __('Calendar'),
            'title' => __('Notice deadlines'),
            'subtitle' => __('Upcoming deadlines'),
            'columns' => [__('Contract'), __('Provider'), __('Deadline')],
            'rows' => [
                ['document-text', __('Mobile plan'), 'Funknetz', __('Today'), 'alert'],
                ['document-text', __('Maintenance'), 'Technik AG', __('In :days days', ['days' => Locales::number(8)]), 'neutral'],
                ['document-text', __('Internet'), 'Glasfaser', __('In :days days', ['days' => Locales::number(21)]), 'neutral'],
            ],
        ],
    ];
@endphp

<section class="examples" id="features" aria-labelledby="questions">
    <p class="kicker">{{ __('Infravo in action') }}</p>
    <h2 id="questions">{{ __('Everyday IT questions') }}<span class="mark">.</span></h2>
    <div class="tour">
        <div class="questions">
            @foreach ($examples as $id => $example)
                <div class="q">
                    <h3>
                        <button class="question" type="button" aria-controls="answer-{{ $id }} example-{{ $id }}">
                            {{ svg('heroicon-o-'.$example['icon'], 'icon') }}
                            {{ $example['question'] }}
                            {{ svg('heroicon-o-chevron-down', 'icon chevron') }}
                        </button>
                    </h3>
                    <p id="answer-{{ $id }}">{{ $example['answer'] }} {{ $example['detail'] }}</p>
                </div>
            @endforeach
        </div>
        <div class="shots" aria-live="polite">
            @foreach ($examples as $id => $example)
                <section class="demo" id="example-{{ $id }}" aria-labelledby="title-{{ $id }}">
                    <div class="demobar">
                        <img class="iv" src="{{ $root }}assets/logo.svg" alt="">
                        {{ $example['area'] }}
                        <span>{{ __('Example') }}</span>
                    </div>
                    <div class="sheet">
                        <h3 id="title-{{ $id }}">{{ $example['title'] }}</h3>
                        <p>{{ $example['subtitle'] }}</p>
                        <table aria-labelledby="title-{{ $id }}">
                            <thead>
                            <tr>
                                @foreach ($example['columns'] as $column)
                                    <th scope="col">{{ $column }}</th>
                                @endforeach
                            </tr>
                            </thead>
                            <tbody>
                            @foreach ($example['rows'] as [$icon, $name, $value, $status, $color])
                                <tr>
                                    <th scope="row"><span>{{ svg('heroicon-o-'.$icon, 'icon') }} {{ $name }}</span></th>
                                    <td>{{ $value }}</td>
                                    <td><span class="tag {{ $color }}">{{ $status }}</span></td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endforeach
        </div>
    </div>
</section>
