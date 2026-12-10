<?php

namespace Tests\Unit\Services;

use App\Services\ServerMachine\Cloud\MachineSamplingDiagnostics as Diagnostic;
use PHPUnit\Framework\TestCase;

class MachineSamplingDiagnosticsTest extends TestCase
{
    public function test_samples_are_bounded_deduplicated_and_never_cross_installations_sessions_or_revisions(): void
    {
        $row = ['installation_id' => 'a', 'runtime' => ['observation_session' => 'one']];
        $probe = ['state' => 'ready', 'revision' => 'v1', 'targets' => [
            ['id' => 't1', 'source_ip' => '1.1.1.1', 'status' => 'reachable']]];
        for ($t=1; $t<=40; ++$t) $row['sampling_trace'] = Diagnostic::append($row, $probe+['checked_at'=>$t], $t);
        self::assertSame(range(9,40), array_keys(Diagnostic::recent($row['sampling_trace'], 40)));
        self::assertSame($row['sampling_trace'], Diagnostic::append($row, $probe+['checked_at'=>40], 43));
        foreach (['installation_id'=>'b','runtime'=>['observation_session'=>'two']] as $key=>$value) {
            self::assertSame([41=>42], Diagnostic::append([$key=>$value]+$row, $probe+['checked_at'=>41], 42)['times']);
        }
        self::assertSame([41=>42], Diagnostic::append($row, ['revision'=>'v2','checked_at'=>41]+$probe, 42)['times']);
        self::assertSame([], Diagnostic::recent($row['sampling_trace'], 161));
        self::assertSame([], Diagnostic::append($row, $probe+['checked_at'=>42], 41));
    }
}
