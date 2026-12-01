<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class UiStackSpacingCssTest extends TestCase
{
    private function css(): string
    {
        return file_get_contents(dirname(__DIR__, 2).'/resources/css/app.css');
    }

    public function test_page_blocks_have_a_general_stack_rule_that_covers_forms_and_alerts(): void
    {
        $css = $this->css();

        $this->assertStringContainsString(':where(.ui-page, .dd-page, .ui-page form, .dd-page form)', $css);
        $this->assertMatchesRegularExpression('/\)\s*\+\s*:where\(\.ui-card, form, section[^)]*\.ui-alert[^)]*\)[^{]*\{\s*margin-top: var\(--dd-stack, 1rem\);/', $css);
    }

    public function test_stack_rule_skips_grid_wrappers_and_overlays(): void
    {
        $css = $this->css();

        foreach (['.dd-set-form', '.dd-tabs__panel', '.ui-card-grid', '.ui-modal', '[hidden]'] as $skip) {
            $this->assertStringContainsString($skip, $css);
        }
        $this->assertMatchesRegularExpression('/:not\([^)]*\.dd-tabs__panel[^)]*\)\s*>/', $css);
    }

    public function test_consecutive_fields_are_spaced(): void
    {
        $this->assertMatchesRegularExpression('/> :where\(\.ui-field[^)]*\) \+ :where\(\.ui-field[^)]*\) \{\s*margin-top: var\(--dd-stack, 1rem\);/', $this->css());
    }
}
