<?php

namespace App\Console\Commands;

use App\Services\Audit\AuditTrail;
use Illuminate\Console\Command;

class AuditNoteCommand extends Command
{
    protected $signature = 'audit:note {event : Event name, e.g. backup.completed} {description : Description} {--severity=info : info, notice, warning or critical} {--property=* : Additional detail as key=value}';

    protected $description = 'Records a system event (backup, restore, update) in the audit log';

    public function handle(): int
    {
        $event = (string) $this->argument('event');
        if (preg_match('/^(backup|restore|update|system)\.[a-z0-9_.]{1,60}$/', $event) !== 1) {
            $this->error('Events must start with backup., restore., update. or system.');

            return self::FAILURE;
        }
        $severity = (string) $this->option('severity');
        if (! array_key_exists($severity, AuditTrail::SEVERITIES)) {
            $this->error('Invalid severity.');

            return self::FAILURE;
        }
        $properties = [];
        foreach ((array) $this->option('property') as $pair) {
            [$key, $value] = array_pad(explode('=', (string) $pair, 2), 2, '');
            if (preg_match('/^[a-z0-9_]{1,40}$/', $key) === 1) {
                $properties[$key] = mb_substr($value, 0, 500);
            }
        }
        $seq = AuditTrail::record($event, (string) $this->argument('description'), [
            'category' => 'system', 'severity' => $severity, 'actor' => null, 'properties' => $properties,
        ]);
        if ($seq === null) {
            $this->error('The entry could not be written.');

            return self::FAILURE;
        }
        $this->info('Audit entry '.$seq.' written.');

        return self::SUCCESS;
    }
}
