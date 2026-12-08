<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ScheduleWithoutProcessesTest extends TestCase
{
    public function test_tarefas_agendadas_nao_dependem_de_proc_open(): void
    {
        Artisan::call('schedule:list');

        $events = app(Schedule::class)->events();

        $this->assertNotEmpty($events);

        foreach ($events as $event) {
            $this->assertInstanceOf(
                CallbackEvent::class,
                $event,
                'Tarefa agendada por comando de shell: '.$event->command
            );
        }
    }
}