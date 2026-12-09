<?php

use Joomla\Component\Regforms\Site\Service\Placeholders;
use PHPUnit\Framework\TestCase;

/** The one placeholder tokenizer (site/src/Service/Placeholders.php). */
class PlaceholdersTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    public function testTokensClassifyEveryKind(): void
    {
        $text = 'Hi [[ coach-name ]], <a href="mailto:[[team:coach-email]]">x</a> [[#list:team]] '
            . "[[#each:student]]\n<li>[[student-name]] [[team-number]]</li>\n[[/each]] [[#table:student]] "
            . '<a href="[[#linkedFormURL:self-schedule]]">go</a> [[editURL]] [[#bogus:x]]';
        $got = array_map(function ($t) {
            unset($t['offset'], $t['length']);
            return $t;
        }, Placeholders::tokens($text));

        $this->assertSame([
            ['content' => ' coach-name ', 'kind' => 'simple', 'key' => 'coach-name', 'each' => null],
            ['content' => 'team:coach-email', 'kind' => 'simple', 'key' => 'team:coach-email', 'each' => null],
            ['content' => '#list:team', 'kind' => 'block', 'block' => 'list', 'code' => 'team'],
            ['content' => '#each:student', 'kind' => 'block', 'block' => 'each', 'code' => 'student'],
            ['content' => 'student-name', 'kind' => 'simple', 'key' => 'student-name', 'each' => 'student'],
            ['content' => 'team-number', 'kind' => 'simple', 'key' => 'team-number', 'each' => 'student'],
            ['content' => '/each', 'kind' => 'close'],
            ['content' => '#table:student', 'kind' => 'block', 'block' => 'table', 'code' => 'student'],
            ['content' => '#linkedFormURL:self-schedule', 'kind' => 'block', 'block' => 'linkedFormURL', 'code' => 'self-schedule'],
            ['content' => 'editURL', 'kind' => 'simple', 'key' => 'editURL', 'each' => null],
            ['content' => '#bogus:x', 'kind' => 'other'],
        ], $got);
    }

    public function testRewriteTouchesOnlyMappedTokensAndKeepsWhitespace(): void
    {
        $text = '<p>[[ team:coach-email ]] and <a href="mailto:[[team:coach-email]]">mail</a>, team-coach-email stays,'
            . ' [[#each:team]][[x]][[/each]] [[#list: team ]]</p>';
        [$out, $changes] = Placeholders::rewrite($text, function (array $t) {
            if ($t['kind'] === 'simple' && $t['key'] === 'team:coach-email') {
                return 'club:coach-email';
            }
            if ($t['kind'] === 'block' && $t['code'] === 'team') {
                return 'club';
            }
            return null;
        });
        $this->assertSame('<p>[[ club:coach-email ]] and <a href="mailto:[[club:coach-email]]">mail</a>, team-coach-email stays,'
            . ' [[#each:club]][[x]][[/each]] [[#list: club ]]</p>', $out);
        $this->assertCount(4, $changes);
        $this->assertSame(['[[#list: team ]]', '[[#list: club ]]'], $changes[3]);
    }

    public function testRewriteValueIsLiteral(): void
    {
        [$out] = Placeholders::rewrite('[[a]]', fn () => 'b$1\\0');
        $this->assertSame('[[b$1\\0]]', $out);
    }

    public function testScriptPatternsAreTheSameRegexes(): void
    {
        $p = Placeholders::forScript();
        $this->assertSame(['source' => '\[\[([^\]]+?)\]\]', 'flags' => ''], $p['any']);
        $this->assertSame('/' . $p['each']['source'] . '/' . $p['each']['flags'], Placeholders::EACH);
        $this->assertSame('/' . $p['simple']['source'] . '/' . $p['simple']['flags'], Placeholders::SIMPLE);
    }

    /** No second parser: the resolver and the editor validator read the shared patterns. */
    public function testNoOtherPlaceholderRegexes(): void
    {
        foreach (['site/src/Service/EmailService.php', 'media/js/emailtemplate-editor.js', 'admin/src/Service/DefinitionReferences.php'] as $file) {
            $this->assertDoesNotMatchRegularExpression('/\\\\\[\\\\\[/', file_get_contents(self::ROOT . '/' . $file), "$file has its own placeholder regex");
        }
    }
}
