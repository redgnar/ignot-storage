<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Form\FormValues;
use ContractRegister\Store\Answer;
use ContractRegister\Store\Mask;
use PHPUnit\Framework\TestCase;

final class MaskTest extends TestCase
{
    private const string ANSWER = '{"content": {"name": "Hill", "email": "….org", "born_on": "1980", "tax_number": null, "unit": {"phones": [{"number": null, "note": "a"}]}}, "masked": ["/email", "/tax_number", "/unit/phones/0/number"]}';

    public function testAMaskIsTakenForAValueNowhere(): void
    {
        // WHEN
        $content = Answer::read(json_decode(self::ANSWER, true))->content();

        // THEN
        self::assertNotNull($content);
        self::assertEquals(['name' => 'Hill', 'email' => new Mask('….org'), 'born_on' => '1980', 'tax_number' => new Mask(''), 'unit' => ['phones' => [['number' => new Mask(''), 'note' => 'a']]]], $content);
        self::assertSame(['….org (masked)', '(masked)'], [(string) new Mask('….org'), (string) new Mask('')]);
        self::assertSame('', FormValues::stored($content)->text('email'));
    }

    public function testAMaskIsNeverSentToTheStore(): void
    {
        // GIVEN
        $content = Answer::read(json_decode(self::ANSWER, true))->content();
        self::assertNotNull($content);
        $form = FormValues::stored($content);

        // THEN
        $this->expectExceptionObject(new \LogicException('A mask is not written back.'));

        // WHEN
        json_encode($form->document(), \JSON_THROW_ON_ERROR);
    }

    public function testAMaskOfNothingIsAnError(): void
    {
        // THEN
        $this->expectException(\UnexpectedValueException::class);

        // WHEN
        Answer::read(['content' => ['name' => 'a'], 'masked' => ['/phones/0/number']])->content();
    }
}
