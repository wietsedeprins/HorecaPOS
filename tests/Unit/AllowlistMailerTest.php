<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Mail\AllowlistMailer;
use App\Services\Mail\LogMailer;
use PHPUnit\Framework\TestCase;

final class AllowlistMailerTest extends TestCase
{
    public function testOnlyListedAddressesAndDomainsGetRealMail(): void
    {
        $real = new LogMailer();
        $log = new LogMailer();
        $m = new AllowlistMailer($real, $log, ['Beheer@Voorbeeld.be', '@test.example', 'andere.example', '']);
        $m->send('beheer@voorbeeld.be', 'A', 'x');
        $m->send('iemand@TEST.example', 'B', 'x');
        $m->send('x@andere.example', 'C', 'x');
        $m->send('lid@voorbeeld.be', 'D', 'x');
        $m->send('x@sub.test.example', 'E', 'x');
        $m->send('geen-adres', 'F', 'x');
        self::assertSame(['A', 'B', 'C'], array_column($real->sent, 'subject'));
        self::assertSame(['[TESTOMGEVING, niet verstuurd] D', '[TESTOMGEVING, niet verstuurd] E', '[TESTOMGEVING, niet verstuurd] F'], array_column($log->sent, 'subject'));
    }

    public function testEmptyListSendsNothing(): void
    {
        $real = new LogMailer();
        $log = new LogMailer();
        (new AllowlistMailer($real, $log, []))->send('a@b.be', 'X', 'y');
        self::assertSame([], $real->sent);
        self::assertCount(1, $log->sent);
    }
}
