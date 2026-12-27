<?php

namespace Tests\Postgres\Operations\PMS;

use Modules\Foundation\Property\Services\CapacityPeriodResolver;
use Modules\Foundation\Property\ValueObjects\CapacityPeriodReadEvidence;
use Modules\Operations\PMS\Services\PhysicalRoomCapacityComposer;
use Tests\PostgresTestCase;

/** Pure synthetic arithmetic. No production authority, database or availability consumer. */
class PhysicalRoomCapacityComposerTest extends PostgresTestCase
{
    public function test_distinct_physical_room_union_and_half_open_edges(): void
    {
        [$window, $packets] = $this->fixture();
        $composer = new PhysicalRoomCapacityComposer();
        $refs = $this->refs($packets);
        $result = $composer->compose($window, 'company-A', 'type-A', $refs, $packets);
        $this->assertNotNull($result);
        $this->assertSame(['room-1','room-2','room-3','room-4'], $result->eligibleRoomIds);
        $this->assertSame(['room-1','room-2'], $result->blockedRoomIds);
        $this->assertSame('PHYSICAL_CAPACITY_NON_BINDING', $result->state);
        $this->assertSame(4, $result->eligibleCount);
        $this->assertSame(2, $result->blockedCount);
        $this->assertSame(2, $result->unblockedPhysicalCount);
        $this->assertSame($window->windowDigest, $result->windowDigest);
        $this->assertSame($this->hash(['physical-capacity-result-v1','company-A','property-A',$window->night,
            $window->exclusiveEndDate,$window->windowDigest,'type-A',$packets['HK']['payload_digest'],
            $packets['ENGINEERING']['payload_digest'],$packets['PMS']['payload_digest'],
            $result->eligibleRoomIds,$result->blockedRoomIds]), $result->digest);
        $this->assertSame($result->digest, $composer->compose($window, 'company-A', 'type-A', $refs, $packets)->digest);
        $this->assertSame(['room-5'], $composer->compose($window, 'company-A', 'type-B', $refs, $packets)->blockedRoomIds);
        $this->assertFalse(property_exists($result, 'available'));
    }

    public function test_complete_known_type_zero_is_not_unknown_and_complete_clear_blocks(): void
    {
        [$window, $packets] = $this->fixture();
        $composer = new PhysicalRoomCapacityComposer();
        $zero = $composer->compose($window, 'company-A', 'type-empty', $this->refs($packets), $packets);
        $this->assertNotNull($zero);
        $this->assertSame(0, $zero->eligibleCount);
        $this->assertSame(0, $zero->blockedCount);
        $this->assertSame(0, $zero->unblockedPhysicalCount);
        $this->assertNull($composer->compose($window, 'company-A', 'type-unknown', $this->refs($packets), $packets));
        foreach (['ENGINEERING', 'PMS'] as $owner) {
            $packets[$owner]['payload'] = [];
            $this->seal($packets[$owner]);
        }
        $clear = $composer->compose($window, 'company-A', 'type-A', $this->refs($packets), $packets);
        $this->assertNotNull($clear);
        $this->assertSame(4, $clear->unblockedPhysicalCount);
        $this->assertSame([], $clear->blockedRoomIds);
        $packets['ENGINEERING']['payload'] = [
            $this->block('b1','room-1',$window->startUtc,null),
            $this->block('b2','room-2',$window->startUtc,null),
            $this->block('b3','room-3',$window->startUtc,null),
            $this->block('b4','room-4',$window->startUtc,null),
        ];
        $this->seal($packets['ENGINEERING']);
        $all = $composer->compose($window, 'company-A', 'type-A', $this->refs($packets), $packets);
        $this->assertNotNull($all);
        $this->assertSame(4, $all->blockedCount);
        $this->assertSame(0, $all->unblockedPhysicalCount);
    }

    public function test_real_resolver_23_and_25_hour_synthetic_windows(): void
    {
        foreach ([['2026-03-08','2026-03-10',23], ['2026-11-01','2026-11-03',25]] as [$date,$last,$hours]) {
            [$window, $packets] = $this->fixture($date, $last);
            $this->assertSame($hours * 3600, $window->elapsedSeconds);
            $r = (new PhysicalRoomCapacityComposer())->compose($window, 'company-A', 'type-A', $this->refs($packets), $packets);
            $this->assertNotNull($r);
            $this->assertSame(['room-1','room-2'], $r->blockedRoomIds);
            $this->assertSame(2, $r->unblockedPhysicalCount);
        }
    }

    public function test_missing_foreign_incomplete_or_incompatible_packet_fails_closed(): void
    {
        [$window, $packets] = $this->fixture();
        $c = new PhysicalRoomCapacityComposer();
        $refs = $this->refs($packets);
        $missing = $packets;
        unset($missing['PMS']);
        $this->assertNull($c->compose($window, 'company-A', 'type-A', $refs, $missing));
        $missingRef = $refs;
        unset($missingRef['HK']);
        $this->assertNull($c->compose($window, 'company-A', 'type-A', $missingRef, $packets));
        $this->assertNull($c->compose($window, 'company-B', 'type-A', $refs, $packets));

        foreach ([
            ['HK','company_id','company-B'], ['ENGINEERING','property_id','property-B'],
            ['PMS','night','2026-03-09'], ['PMS','start_boundary_digest',str_repeat('e',64)],
            ['HK','end_boundary_digest',str_repeat('a',64)], ['ENGINEERING','window_digest',str_repeat('b',64)],
            ['HK','complete',false], ['PMS','complete',1], ['HK','coverage_from',$window->exclusiveEndDate],
            ['HK','coverage_until',$window->night], ['ENGINEERING','coverage_from',$window->endUtc],
            ['PMS','coverage_until',$window->startUtc], ['ENGINEERING','coverage_until','2026-03-11T00:00:00+00:00'],
            ['PMS','catalogue_digest',str_repeat('9',64)], ['HK','catalogue_digest',str_repeat('8',64)],
            ['PMS','owner','ENGINEERING'], ['PMS','certificate_id',''], ['HK','revision',-1],
            ['ENGINEERING','revision','0'], ['PMS','source_digest','bad'],
        ] as [$owner,$key,$value]) {
            $bad = $packets;
            $bad[$owner][$key] = $value;
            $this->seal($bad[$owner]);
            $this->assertNull($c->compose($window, 'company-A', 'type-A', $this->refs($bad), $bad), $owner.'.'.$key);
        }
        foreach (['certificate_id','revision','source_digest','payload_digest'] as $key) {
            $bad = $refs;
            $bad['PMS'][$key] = $key === 'revision' ? 999 : str_repeat('f',64);
            $this->assertNull($c->compose($window, 'company-A', 'type-A', $bad, $packets), $key);
        }
        $bad = $packets;
        $bad['PMS']['payload'][3]['end_utc'] = null;
        $this->assertNull($c->compose($window, 'company-A', 'type-A', $refs, $bad));
        $bad = $packets;
        $bad['PMS']['payload_digest'] = str_repeat('f',64);
        $this->assertNull($c->compose($window, 'company-A', 'type-A', $this->refs($bad), $bad));
    }

    public function test_wider_complete_coverage_and_exact_result_digest_binding(): void
    {
        [$window, $packets] = $this->fixture();
        $composer = new PhysicalRoomCapacityComposer();
        $original = $composer->compose($window, 'company-A', 'type-A', $this->refs($packets), $packets);
        $this->assertNotNull($original);
        $packets['HK']['coverage_from'] = '2026-03-01';
        $packets['HK']['coverage_until'] = '2026-04-01';
        $this->seal($packets['HK']);
        foreach (['ENGINEERING','PMS'] as $owner) {
            $packets[$owner]['catalogue_digest'] = $packets['HK']['payload_digest'];
            $packets[$owner]['coverage_from'] = '2026-03-01T00:00:00Z';
            $packets[$owner]['coverage_until'] = '2026-04-01T00:00:00Z';
            $this->seal($packets[$owner]);
        }
        $r = $composer->compose($window, 'company-A', 'type-A', $this->refs($packets), $packets);
        $this->assertNotNull($r);
        $this->assertSame($original->blockedRoomIds, $r->blockedRoomIds);
        $this->assertNotSame($original->digest, $r->digest);
        $this->assertSame($packets['HK']['payload_digest'], $r->cataloguePacketDigest);
        $this->assertSame($packets['ENGINEERING']['payload_digest'], $r->engineeringPacketDigest);
        $this->assertSame($packets['PMS']['payload_digest'], $r->pmsPacketDigest);
    }

    public function test_malformed_duplicate_catalogue_and_block_rows_reject_even_other_types(): void
    {
        [$window, $packets] = $this->fixture();
        $c = new PhysicalRoomCapacityComposer();
        $hk = $packets['HK']['payload'];
        $eng = $packets['ENGINEERING']['payload'];
        foreach ([
            ['HK',['types'=>[],'rooms'=>$hk['rooms']]],
            ['HK',['types'=>$hk['types'],'rooms'=>[]]],
            ['HK',['types'=>['type-A','type-A','type-B'],'rooms'=>$hk['rooms']]],
            ['HK',['types'=>array_reverse($hk['types']),'rooms'=>$hk['rooms']]],
            ['HK',['types'=>$hk['types'],'rooms'=>array_reverse($hk['rooms'])]],
            ['HK',['types'=>$hk['types'],'rooms'=>[$hk['rooms'][0],$hk['rooms'][0]]]],
            ['HK',['types'=>$hk['types'],'rooms'=>[['room_id'=>'room-1','room_type_id'=>'unmapped']]]],
            ['HK',['types'=>$hk['types'],'rooms'=>[['room_id'=>1,'room_type_id'=>'type-A']]]],
            ['HK',['types'=>$hk['types'],'rooms'=>[['room_id'=>'room-1','room_type_id'=>'type-A','is_active'=>true]]]],
            ['ENGINEERING', [$eng[0],$eng[0]]],
            ['ENGINEERING', array_reverse($eng)],
            ['PMS', [$this->block('b1','foreign-room',$window->startUtc,null)]],
            ['PMS', [$this->block('b1','room-5',$window->endUtc,$window->startUtc)]],
            ['PMS', [$this->block('b1','room-5','2026-02-30T00:00:00Z',null)]],
            ['PMS', [$this->block('b1','room-5','2026-03-08T05:00:00.5Z',null)]],
            ['PMS', [$this->block('b1','room-5','2026-03-08T05:00:00+00:00',null)]],
            ['PMS', [$this->block('b1','room-5',$window->startUtc,'bad')]],
            ['PMS', [['block_id'=>'b1','room_id'=>'room-1','start_utc'=>$window->startUtc]]],
            ['PMS', [['block_id'=>'b1','room_id'=>'room-1','start_utc'=>$window->startUtc,'end_utc'=>null,'status'=>'active']]],
        ] as [$owner,$payload]) {
            $bad = $packets;
            $bad[$owner]['payload'] = $payload;
            $this->seal($bad[$owner]);
            if ($owner === 'HK') {
                foreach (['ENGINEERING','PMS'] as $link) {
                    $bad[$link]['catalogue_digest'] = $bad['HK']['payload_digest'];
                    $this->seal($bad[$link]);
                }
            }
            $this->assertNull($c->compose($window, 'company-A', 'type-A', $this->refs($bad), $bad), $owner);
        }
    }

    public function test_invalid_foundation_window_cannot_become_technical_evidence(): void
    {
        [$window, $packets] = $this->fixture();
        $c = new PhysicalRoomCapacityComposer();
        foreach ([
            ['night','0000-01-01'], ['night','2026-02-30'],
            ['exclusiveEndDate',$window->night], ['exclusiveEndDate','2026-03-10'],
            ['startUtc',$window->endUtc], ['endUtc','infinity'], ['elapsedSeconds',86400],
            ['startBoundaryDigest','bad'], ['endBoundaryDigest',$window->startBoundaryDigest], ['windowDigest',str_repeat('f',64)],
        ] as [$key,$value]) {
            $data = get_object_vars($window);
            $data[$key] = $value;
            $badWindow = new CapacityPeriodReadEvidence(...$data);
            $this->assertNull($c->compose($badWindow, 'company-A', 'type-A', $this->refs($packets), $packets), $key);
        }
    }

    public function test_lexical_ids_are_not_coerced_to_numeric_identity(): void
    {
        [$window, $packets] = $this->fixture();
        $packets['HK']['payload'] = ['types'=>['01','1'],'rooms'=>[
            ['room_id'=>'01','room_type_id'=>'01'], ['room_id'=>'1','room_type_id'=>'1']]];
        $this->seal($packets['HK']);
        foreach (['ENGINEERING','PMS'] as $owner) {
            $packets[$owner]['catalogue_digest'] = $packets['HK']['payload_digest'];
            $packets[$owner]['payload'] = [$this->block('b','01',$window->startUtc,null)];
            $this->seal($packets[$owner]);
        }
        $c = new PhysicalRoomCapacityComposer();
        $this->assertSame(['01'], $c->compose($window, 'company-A', '01', $this->refs($packets), $packets)->blockedRoomIds);
        $this->assertSame(['1'], $c->compose($window, 'company-A', '1', $this->refs($packets), $packets)->eligibleRoomIds);
        $this->assertSame(1, $c->compose($window, 'company-A', '1', $this->refs($packets), $packets)->unblockedPhysicalCount);
    }

    private function fixture(string $date = '2026-03-08', string $last = '2026-03-10'): array
    {
        $resolver = new CapacityPeriodResolver();
        $v = ['property_id'=>'property-A','id'=>'synthetic-v1','revision'=>1,'effective_date'=>$date,
            'zone'=>'America/New_York','anchor'=>'00:00:00','coverage_first'=>$date,'coverage_last'=>$last,
            'coverage_id'=>'synthetic-c1','coverage_revision'=>1,
            'rules_digest'=>$resolver->rules('America/New_York',$date,$last),
            'approval_ref'=>'synthetic-only','coverage_approval_ref'=>'synthetic-only'];
        $w = $resolver->resolve('property-A',$date,[$v]);
        $this->assertNotNull($w);
        $window = new CapacityPeriodReadEvidence('property-A',$date,$w->end->date,$w->start->utc,$w->end->utc,
            $w->elapsedSeconds,$w->start->digest,$w->end->digest,$w->digest);
        $before = (new \DateTimeImmutable($window->startUtc))->modify('-1 hour')->format('Y-m-d\TH:i:s\Z');
        $inside = (new \DateTimeImmutable($window->startUtc))->modify('+1 hour')->format('Y-m-d\TH:i:s\Z');
        $payload = ['types'=>['type-A','type-B','type-empty'], 'rooms'=>[]];
        foreach (range(1,5) as $n) {
            $payload['rooms'][] = ['room_id'=>'room-'.$n,'room_type_id'=>$n===5?'type-B':'type-A'];
        }
        $hk = $this->packet($window,'HK',2,$date,$w->end->date,null,$payload);
        $eng = $this->packet($window,'ENGINEERING',0,$window->startUtc,$window->endUtc,$hk['payload_digest'],[
            $this->block('b1','room-1',$before,null),
            $this->block('b2','room-1',$window->startUtc,$inside),
            $this->block('b3','room-2',$before,$window->startUtc),
            $this->block('b4','room-3',$inside,$inside),
            $this->block('b5','room-5',$window->startUtc,$inside),
        ]);
        $pms = $this->packet($window,'PMS',3,$window->startUtc,$window->endUtc,$hk['payload_digest'],[
            $this->block('b1','room-1',$window->startUtc,null),
            $this->block('b2','room-2',$inside,$window->endUtc),
            $this->block('b3','room-3',$window->endUtc,null),
            $this->block('b4','room-4',$before,$window->startUtc),
        ]);

        return [$window,['HK'=>$hk,'ENGINEERING'=>$eng,'PMS'=>$pms]];
    }

    private function block(string $id, string $room, string $from, ?string $until): array
    {
        return ['block_id'=>$id,'room_id'=>$room,'start_utc'=>$from,'end_utc'=>$until];
    }

    private function packet(CapacityPeriodReadEvidence $w, string $owner, int $revision, string $from, string $until, ?string $catalogue, array $payload): array
    {
        $packet = ['owner'=>$owner,'company_id'=>'company-A','property_id'=>$w->propertyId,'night'=>$w->night,
            'exclusive_date'=>$w->exclusiveEndDate,'window_digest'=>$w->windowDigest,'start_boundary_digest'=>$w->startBoundaryDigest,
            'end_boundary_digest'=>$w->endBoundaryDigest,'certificate_id'=>'synthetic-cert-'.$owner,'revision'=>$revision,
            'source_digest'=>hash('sha256','synthetic-source-'.$owner),'complete'=>true,'coverage_from'=>$from,
            'coverage_until'=>$until,'catalogue_digest'=>$catalogue,'payload'=>$payload,'payload_digest'=>''];
        $this->seal($packet);

        return $packet;
    }

    private function seal(array &$packet): void
    {
        $values = array_values(array_diff_key($packet, ['payload_digest'=>true]));
        $packet['payload_digest'] = $this->hash(['physical-capacity-packet-v1',...$values]);
    }

    private function refs(array $packets): array
    {
        $refs = [];
        foreach ($packets as $owner=>$packet) {
            $refs[$owner] = array_intersect_key($packet,array_flip(['certificate_id','revision','source_digest','payload_digest']));
        }

        return $refs;
    }

    private function hash(array $values): string
    {
        return hash('sha256',json_encode($values,JSON_THROW_ON_ERROR));
    }
}
