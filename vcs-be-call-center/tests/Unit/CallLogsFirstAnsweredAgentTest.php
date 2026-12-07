<?php

namespace Tests\Unit;

use App\Http\Controllers\Managers\CallTicketController;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class CallLogsFirstAnsweredAgentTest extends TestCase
{
    private function firstAnsweredAgent(array $legs): string
    {
        $method = new ReflectionMethod(CallTicketController::class, 'firstAnsweredAgent');
        $controller = (new \ReflectionClass(CallTicketController::class))->newInstanceWithoutConstructor();

        return $method->invoke($controller, $legs);
    }

    public function test_returns_earliest_answering_agent_not_first_in_list(): void
    {
        // CDR đọc mới nhất trước: máy được mời hội nghị (2002) đứng đầu danh sách
        $legs = [
            ['agent' => '2002', 'startTs' => 1795937573],
            ['agent' => '2001', 'startTs' => 1795937559],
            ['agent' => '2000', 'startTs' => 1795937624],
        ];

        $this->assertSame('2001', $this->firstAnsweredAgent($legs));
    }

    public function test_returns_empty_when_nobody_answered(): void
    {
        $this->assertSame('', $this->firstAnsweredAgent([]));
    }
}
