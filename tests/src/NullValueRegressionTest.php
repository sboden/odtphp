<?php

namespace Odtphp\Tests;

use Odtphp\Odf;
use ReflectionClass;

require_once 'OdtTestCase.php';

class NullValueRegressionTest extends OdtTestCase {

    private Odf $odf;
    private \ReflectionMethod $method;

    protected function setUp(): void {
        parent::setUp();
        $this->odf = new Odf(
            __DIR__ . '/files/input/BasicTest1.odt',
            $this->odfPhpZipConfig()
        );
        $this->method = (new ReflectionClass($this->odf))
            ->getMethod('recursiveHtmlspecialchars');
    }

    /**
     * Test that demonstrates the behavior that was fixed.
     * This test shows that the current implementation correctly handles null values
     * without throwing errors, which was the issue before the fix.
     */
    public function testNullValueHandlingAfterFix(): void {
        $result = $this->method->invoke($this->odf, null);
        $this->assertEquals('', $result);

        $result = $this->method->invoke($this->odf, [null, 'test', null]);
        $this->assertEquals(['', 'test', ''], $result);
    }

    /**
     * Test that demonstrates the integration behavior after the fix.
     * This shows that setVars and setVariable methods work correctly with null values.
     */
    public function testIntegrationBehaviorAfterFix(): void {
        $this->odf->setVars('titre', null, true, 'UTF-8');
        $this->odf->setVariable('message', null, true);

        $this->assertTrue($this->odf->variableExists('titre'));
        $this->assertTrue($this->odf->variableExists('message'));
    }

    /**
     * Test that demonstrates the behavior with various edge cases that were problematic before the fix.
     */
    public function testEdgeCaseHandlingAfterFix(): void {
        $edgeCasesExpected = [
            [null,                      ''],
            [[null],                    ['']],
            [[null, null, null],        ['', '', '']],
            [['test', null, 'value'],   ['test', '', 'value']],
            [[null, 'test', null],      ['', 'test', '']],
            [[[null], 'test'],          [[''], 'test']],
            [['test', [null]],          ['test', ['']]],
            [[[null, 'test'], null],    [['', 'test'], '']],
        ];

        foreach ($edgeCasesExpected as [$case, $expected]) {
            $result = $this->method->invoke($this->odf, $case);
            $this->assertEquals($expected, $result, "Failed for case: " . var_export($case, true));
        }
    }

    /**
     * Test that demonstrates the behavior with complex nested structures.
     */
    public function testComplexNestedStructuresAfterFix(): void {
        $complexStructure = [
            'users' => [
                [
                    'name' => 'John',
                    'email' => null,
                    'preferences' => [
                        'theme' => 'dark',
                        'notifications' => null
                    ]
                ],
                [
                    'name' => null,
                    'email' => 'jane@example.com',
                    'preferences' => null
                ],
                null,
                [
                    'name' => 'Bob',
                    'email' => 'bob@example.com',
                    'preferences' => [
                        'theme' => null,
                        'notifications' => true
                    ]
                ]
            ],
            'settings' => null,
            'metadata' => [
                'version' => '1.0',
                'author' => null,
                'tags' => [null, 'important', null]
            ]
        ];

        $result = $this->method->invoke($this->odf, $complexStructure);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('users', $result);
        $this->assertArrayHasKey('settings', $result);
        $this->assertArrayHasKey('metadata', $result);

        $this->assertEquals('', $result['settings']);
        $this->assertEquals('', $result['metadata']['author']);
    }

    /**
     * Test that demonstrates the behavior with different data types.
     */
    public function testDataTypeHandlingAfterFix(): void {
        $mixedData = [
            'string' => 'test',
            'null' => null,
            'integer' => 123,
            'float' => 123.45,
            'boolean_true' => true,
            'boolean_false' => false,
            'empty_string' => '',
            'zero' => 0,
            'array_with_nulls' => [null, 'test', null],
            'nested_null' => [['deep' => null]]
        ];

        $result = $this->method->invoke($this->odf, $mixedData);

        $this->assertEquals('test', $result['string']);
        $this->assertEquals('', $result['null']);
        $this->assertEquals('123', $result['integer']);
        $this->assertEquals('123.45', $result['float']);
        $this->assertEquals('1', $result['boolean_true']);
        $this->assertEquals('', $result['boolean_false']);
        $this->assertEquals('', $result['empty_string']);
        $this->assertEquals('0', $result['zero']);
        $this->assertEquals(['', 'test', ''], $result['array_with_nulls']);
        $this->assertEquals([['deep' => '']], $result['nested_null']);
    }

    /**
     * Test that demonstrates the behavior with HTML special characters and null values mixed.
     */
    public function testHtmlSpecialCharsWithNullsAfterFix(): void {
        $htmlWithNulls = [
            'safe_text' => 'Normal text',
            'null_value' => null,
            'html_script' => '<script>alert("test")</script>',
            'html_entities' => '&lt;test&gt;',
            'mixed_array' => [
                'safe' => 'Safe content',
                'null' => null,
                'html' => '<div>Content</div>',
                'empty' => ''
            ],
            'nested_html' => [
                'level1' => [
                    'level2' => [
                        'content' => '<p>Paragraph</p>',
                        'null_content' => null
                    ]
                ]
            ]
        ];

        $result = $this->method->invoke($this->odf, $htmlWithNulls);

        $this->assertEquals('&lt;script&gt;alert(&quot;test&quot;)&lt;/script&gt;', $result['html_script']);
        $this->assertEquals('&amp;lt;test&amp;gt;', $result['html_entities']);
        $this->assertEquals('&lt;div&gt;Content&lt;/div&gt;', $result['mixed_array']['html']);
        $this->assertEquals('&lt;p&gt;Paragraph&lt;/p&gt;', $result['nested_html']['level1']['level2']['content']);

        $this->assertEquals('', $result['null_value']);
        $this->assertEquals('', $result['mixed_array']['null']);
        $this->assertEquals('', $result['nested_html']['level1']['level2']['null_content']);
    }
}
