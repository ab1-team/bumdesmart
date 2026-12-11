<?php

namespace Tests\Unit;

use App\Utils\KeuanganUtil;
use PHPUnit\Framework\TestCase;

class KeuanganUtilTest extends TestCase
{
    public function test_mengenali_kode_ikhtisar_laba_rugi_lama_dan_baru(): void
    {
        $this->assertTrue(KeuanganUtil::isIkhtisarLabaRugi('3.2.01.02'));
        $this->assertTrue(KeuanganUtil::isIkhtisarLabaRugi('3.2.02.01'));
        $this->assertFalse(KeuanganUtil::isIkhtisarLabaRugi('3.2.01.01'));
        $this->assertFalse(KeuanganUtil::isIkhtisarLabaRugi(null));
    }
}
