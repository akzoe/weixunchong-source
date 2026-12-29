<?php

use PHPUnit\Framework\TestCase;

/**
 * C4 值域单轨化（2026-07-03）：运行时活轨全是中文——首页 option 值 →
 * HomePrefillService 白名单 → wx_submitted_info 存储 → publish radio → E2E 断言。
 * 英文轨（male/small… + LabelCn 映射）实为不可达死代码，已删除；
 * GENDERS/SIZES 即中文 canonical 单轨，须与首页/发布页 option 值逐字节一致。
 */
final class HomeFormFieldsTest extends TestCase
{
    public function testGendersContainsExactlyThreeCanonicalCnValues(): void
    {
        $this->assertSame(['公', '母', '未知'], HomeFormFields::GENDERS);
    }

    public function testSizesContainsExactlyThreeCanonicalCnValues(): void
    {
        $this->assertSame(['小型', '中型', '大型'], HomeFormFields::SIZES);
    }

    public function testHomeViewOptionValuesMatchCanonicalTrack(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/views/pages/home/index.php');

        foreach (HomeFormFields::GENDERS as $g) {
            $this->assertStringContainsString('value="' . $g . '"', $view, "首页缺性别 option {$g}");
        }
        foreach (HomeFormFields::SIZES as $s) {
            $this->assertStringContainsString('value="' . $s . '"', $view, "首页缺体型 option {$s}");
        }
    }

    public function testIsValidSpeciesStillDelegatesToSpeciesConfig(): void
    {
        $this->assertTrue(HomeFormFields::isValidSpecies('CAT'));
        $this->assertTrue(HomeFormFields::isValidSpecies('dog'));
        $this->assertFalse(HomeFormFields::isValidSpecies('bird'));
    }
}
