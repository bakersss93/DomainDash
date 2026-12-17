<?php

namespace Tests\Unit;

use App\Services\Barracuda\BackupTotals;
use PHPUnit\Framework\TestCase;

class BackupTotalsTest extends TestCase
{
    public function test_sources_are_read_labelled_and_ranked_and_size_is_kept(): void
    {
        $t = BackupTotals::extract([
            ['name' => 'Backups by source', 'data' => [['source' => 'onedrive', 'count' => 5], ['source' => 'Exchange', 'count' => '20'], ['source' => 'weird_thing', 'count' => 1]]],
            ['name' => 'Data size backed up', 'data' => [['count' => 2048]]],
            ['name' => 'Other', 'data' => []],
        ]);

        $this->assertSame(['Email (Exchange)' => 20, 'OneDrive' => 5, 'Weird thing' => 1], $t['sources']);
        $this->assertSame(2048, $t['size']);
        $this->assertNull(BackupTotals::extract([['name' => 'Something else', 'data' => []]]));
        $this->assertSame('1.5 KB', BackupTotals::bytes(1536));
        $this->assertSame('—', BackupTotals::bytes(null));
    }
}
