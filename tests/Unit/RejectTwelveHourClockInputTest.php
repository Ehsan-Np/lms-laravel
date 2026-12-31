<?php

namespace Tests\Unit;

use App\Http\Middleware\RejectTwelveHourClockInput;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

class RejectTwelveHourClockInputTest extends TestCase
{
    public function test_rejects_meridiem_strings_for_time_fields_without_calling_handler(): void
    {
        $request = Request::create('/api/reminders', 'POST', [
            'remind_at' => '2026-12-18 03:15 PM',
            'body' => 'This ordinary note may contain the string PM without being treated as a time field.',
        ]);
        $called = false;
        $response = (new RejectTwelveHourClockInput)->handle($request, function () use (&$called): Response {
            $called = true;

            return new Response('unexpected');
        });

        $this->assertFalse($called);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('remind_at', $response->getContent());
    }

    public function test_allows_24_hour_values_and_ordinary_text(): void
    {
        $request = Request::create('/api/reminders', 'POST', [
            'remind_at' => '2026-12-18T15:15',
            'body' => 'School club PM is just a label, not a timestamp.',
        ]);
        $response = (new RejectTwelveHourClockInput)->handle($request, fn (): Response => new Response('ok', 200));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', $response->getContent());
    }

    public function test_checks_nested_time_fields_in_bulk_payloads(): void
    {
        $request = Request::create('/api/import', 'POST', [
            'rows' => [['planned_time' => '7:15 am']],
        ]);
        $response = (new RejectTwelveHourClockInput)->handle($request, fn (): Response => new Response('unexpected'));

        $this->assertSame(422, $response->getStatusCode());
    }
}
