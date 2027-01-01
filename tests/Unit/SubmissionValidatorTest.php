<?php

use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Component\Regforms\Site\Service\SubmissionValidator;
use Joomla\Database\DatabaseInterface;
use PHPUnit\Framework\TestCase;

class SubmissionValidatorTest extends TestCase
{
    private SubmissionValidator $validator;
    private object $formDef;

    protected function setUp(): void
    {
        $this->validator = new SubmissionValidator($this->createMock(DatabaseInterface::class));
        $this->formDef = (object) ['id' => 10, 'tournament_id' => 1];

        $fields = [
            1 => ['TEXT', 'Name', true, [], []],
            2 => ['EMAIL', 'Email', false, [], []],
            3 => ['NUMBER', 'Age', false, [], ['min' => 5, 'max' => 18]],
            4 => ['MULTIPLE_CHOICE', 'Size', false, ['S', 'M', 'L'], []],
            5 => ['CHECKBOX', 'Events', false, ['Oral Argument', 'Written'], []],
            6 => ['SECTION_HEADER', 'Header', false, [], []],
            7 => ['GRID', 'Grid', false, [], ['rows' => ['Row A', 'Row B'], 'columns' => ['Yes', 'No']]],
            8 => ['CHECKBOX_GRID', 'CGrid', false, [], ['rows' => ['R1'], 'columns' => ['X', 'Y']]],
            9 => ['DATE', 'Birthday', false, [], []],
            11 => ['SCALE', 'Rating', false, [], ['min' => 1, 'max' => 5]],
        ];
        $cache = [];
        foreach ($fields as $id => [$type, $label, $required, $options, $config]) {
            $cache[$id] = (object) [
                'id' => $id, 'field_type' => $type, 'label' => $label, 'required' => $required ? 1 : 0,
                'optionsList' => $options, 'config' => $config,
            ];
        }
        $prop = new ReflectionProperty(SubmissionValidator::class, 'fieldCache');
        $prop->setValue($this->validator, [10 => $cache]);
    }

    private function answers(array $map): array
    {
        $out = [];
        foreach ($map as $id => $answer) {
            $out[] = ['fieldId' => $id, 'answer' => $answer];
        }
        return $out;
    }

    public function testUuidFormat(): void
    {
        $this->assertTrue(SubmissionValidator::isUuid('3f2b8c1e-9d4a-4b7e-8c21-0a1b2c3d4e5f'));
        $this->assertFalse(SubmissionValidator::isUuid('<script src=//ab.cd></script>'));
        $this->assertFalse(SubmissionValidator::isUuid('3F2B8C1E-9D4A-4B7E-8C21-0A1B2C3D4E5F'));
        $this->assertFalse(SubmissionValidator::isUuid(''));
        $this->assertFalse(SubmissionValidator::isUuid(null));
    }

    public function testNewUuidIsValidAndUnique(): void
    {
        $seen = [];
        for ($i = 0; $i < 200; $i++) {
            $u = SubmissionValidator::newUuid();
            $this->assertTrue(SubmissionValidator::isUuid($u), $u);
            $this->assertSame('4', $u[14]);
            $seen[$u] = true;
        }
        $this->assertCount(200, $seen);
    }

    public function testValidAnswersAreNormalised(): void
    {
        $values = $this->validator->normaliseAnswers($this->formDef, array_merge(
            $this->answers([1 => 'Alice', 2 => 'a@example.org', 3 => '12', 4 => 'M', 5 => ['Oral Argument', 'Written'],
                7 => 'Row A: Yes | Row B: No', 8 => 'R1: X, Y', 9 => '2010-02-28', 11 => '5']),
            [['fieldId' => null, 'answer' => 'timestamp ignored']]
        ));
        $this->assertSame('Oral Argument | Written', $values[5]);
        $this->assertSame('Alice', $values[1]);
        $this->assertArrayNotHasKey(0, $values);
        $this->assertSame('a@example.org', $this->validatorEmail($values));
    }

    private function validatorEmail(array $values): ?string
    {
        return $this->validator->findSubmitterEmail(10, $values);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rejectedProvider')]
    public function testRejected(array $answers, string $messagePart): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($messagePart, '/') . '/');
        $this->validator->normaliseAnswers($this->formDef, $this->answers($answers));
    }

    public static function rejectedProvider(): array
    {
        return [
            'required missing' => [[2 => 'a@example.org'], '“Name” is required'],
            'required blank' => [[1 => '   '], '“Name” is required'],
            'bad email' => [[1 => 'A', 2 => 'not-an-email'], 'valid email'],
            'email header injection' => [[1 => 'A', 2 => "a@example.org\r\nBcc: x@y.z"], 'valid email'],
            'number below min' => [[1 => 'A', 3 => '4'], 'at least 5'],
            'number not numeric' => [[1 => 'A', 3 => 'ten'], 'must be a number'],
            'unknown choice' => [[1 => 'A', 4 => 'XL'], 'not one of the choices'],
            'unknown checkbox choice' => [[1 => 'A', 5 => 'Oral Argument | Hacking'], 'not one of the choices'],
            'field from another form' => [[1 => 'A', 999 => 'x'], 'form has changed'],
            'display-only field' => [[1 => 'A', 6 => 'x'], 'could not be read'],
            'grid unknown row' => [[1 => 'A', 7 => 'Row C: Yes'], 'unknown row'],
            'grid unknown column' => [[1 => 'A', 7 => 'Row A: Maybe'], 'not one of the choices'],
            'bad date' => [[1 => 'A', 9 => '2010-02-30'], 'valid date'],
            'scale out of range' => [[1 => 'A', 11 => '6'], 'between 1 and 5'],
            'too long' => [[1 => str_repeat('x', 10001)], 'too long'],
        ];
    }

    public function testDuplicateFieldRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->validator->normaliseAnswers($this->formDef, [
            ['fieldId' => 1, 'answer' => 'A'],
            ['fieldId' => 1, 'answer' => 'B'],
        ]);
    }

    public function testParseGridAnswer(): void
    {
        $parsed = SubmissionValidator::parseGridAnswer('Row A: Yes | Row AB: No', ['Row A', 'Row AB'], false);
        $this->assertSame([['Row A', ['Yes']], ['Row AB', ['No']]], $parsed);

        $parsed = SubmissionValidator::parseGridAnswer('R1: X, Y', ['R1'], true);
        $this->assertSame([['R1', ['X', 'Y']]], $parsed);
    }
}
