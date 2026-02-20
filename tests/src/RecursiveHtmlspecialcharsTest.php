<?php

namespace Odtphp\Tests;

use Odtphp\Odf;
use ReflectionClass;

require_once 'OdtTestCase.php';

class RecursiveHtmlspecialcharsTest extends OdtTestCase {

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
     * Test that recursiveHtmlspecialchars handles null values correctly.
     * This tests the fix from the GitHub commit where null values were causing errors.
     */
    public function testRecursiveHtmlspecialcharsWithNullValue(): void {
        $result = $this->method->invoke($this->odf, null);
        $this->assertEquals('', $result);
    }

    /**
     * Test that recursiveHtmlspecialchars handles various null-like values correctly.
     */
    public function testRecursiveHtmlspecialcharsWithNullLikeValues(): void {
        $testCases = [
            '' => '',
            '0' => '0', // string key only
            true => '1',
        ];

        foreach ($testCases as $input => $expected) {
            $result = $this->method->invoke($this->odf, $input);
            $this->assertEquals($expected, $result, "Failed for input: " . var_export($input, true));
        }
        // Add explicit tests for null, integer 0, and boolean false
        $this->assertEquals('', $this->method->invoke($this->odf, null), "Failed for input: null");
        $this->assertEquals('0', $this->method->invoke($this->odf, 0), "Failed for input: 0 (int)");
        $this->assertEquals('', $this->method->invoke($this->odf, false), "Failed for input: false (bool)");
    }

    /**
     * Test that recursiveHtmlspecialchars handles arrays with null values correctly.
     */
    public function testRecursiveHtmlspecialcharsWithArrayContainingNull(): void {
        $result = $this->method->invoke($this->odf, ['test', null, 'value', null]);
        $this->assertEquals(['test', '', 'value', ''], $result);
    }

    /**
     * Test that recursiveHtmlspecialchars handles nested arrays with null values correctly.
     */
    public function testRecursiveHtmlspecialcharsWithNestedArrays(): void {
        $input = [
            'level1' => [
                'level2' => [
                    'value1' => 'test',
                    'value2' => null,
                    'value3' => 'another'
                ],
                'level2b' => null
            ],
            'top_level' => null
        ];

        $expected = [
            'level1' => [
                'level2' => [
                    'value1' => 'test',
                    'value2' => '',
                    'value3' => 'another'
                ],
                'level2b' => ''
            ],
            'top_level' => ''
        ];

        $result = $this->method->invoke($this->odf, $input);
        $this->assertEquals($expected, $result);
    }

    /**
     * Test that recursiveHtmlspecialchars properly encodes HTML special characters.
     */
    public function testRecursiveHtmlspecialcharsWithSpecialCharacters(): void {
        $result = $this->method->invoke($this->odf, '<script>alert("test")</script>');
        $this->assertEquals('&lt;script&gt;alert(&quot;test&quot;)&lt;/script&gt;', $result);
    }

    /**
     * Test that setVars method handles null values correctly when encoding is enabled.
     */
    public function testSetVarsWithNullValueAndEncoding(): void {
        $this->odf->setVars('titre', null, true, 'UTF-8');
        $this->assertTrue($this->odf->variableExists('titre'));
    }

    /**
     * Test that setVars method handles null values correctly when encoding is disabled.
     */
    public function testSetVarsWithNullValueAndNoEncoding(): void {
        $this->odf->setVars('titre', null, false, 'UTF-8');
        $this->assertTrue($this->odf->variableExists('titre'));
    }

    /**
     * Test that setVariable method (alias for setVars) handles null values correctly.
     */
    public function testSetVariableWithNullValue(): void {
        $this->odf->setVariable('titre', null, true);
        $this->assertTrue($this->odf->variableExists('titre'));
    }

    /**
     * Test integration with actual ODT file processing using null values.
     */
    public function testIntegrationWithNullValues(): void {
        $this->odf->setVars('titre', null, true, 'UTF-8');
        $this->odf->setVars('message', 'Normal message', true, 'UTF-8');

        $output_name = __DIR__ . '/files/output/NullValueTestOutput.odt';
        $this->odf->saveToDisk($output_name);
        $this->assertFileExists($output_name);
        unlink($output_name);
    }

    /**
     * Test that the fix works with both PHPZip and PclZip configurations.
     */
    public function testNullValueHandlingWithPclZip(): void {
        $pclOdf = new Odf(
            __DIR__ . '/files/input/BasicTest1.odt',
            $this->odfPclZipConfig()
        );
        $result = $this->method->invoke($pclOdf, null);
        $this->assertEquals('', $result);
    }

    /**
     * Test edge case with mixed data types in arrays.
     */
    public function testMixedDataTypesInArrays(): void {
        $input = [
            'string' => 'test',
            'null' => null,
            'integer' => 123,
            'boolean' => true,
            'empty_string' => '',
            'zero' => 0,
            'false' => false
        ];

        $expected = [
            'string' => 'test',
            'null' => '',
            'integer' => '123',
            'boolean' => '1',
            'empty_string' => '',
            'zero' => '0',
            'false' => ''
        ];

        $result = $this->method->invoke($this->odf, $input);
        $this->assertEquals($expected, $result);
    }

    /**
     * Test that the method handles very deep nested arrays correctly.
     */
    public function testDeepNestedArrays(): void {
        $input = [
            'level1' => [
                'level2' => [
                    'level3' => [
                        'level4' => [
                            'level5' => [
                                'value' => null,
                                'text' => '<script>alert("test")</script>'
                            ]
                        ]
                    ]
                ]
            ]
        ];

        $expected = [
            'level1' => [
                'level2' => [
                    'level3' => [
                        'level4' => [
                            'level5' => [
                                'value' => '',
                                'text' => '&lt;script&gt;alert(&quot;test&quot;)&lt;/script&gt;'
                            ]
                        ]
                    ]
                ]
            ]
        ];

        $result = $this->method->invoke($this->odf, $input);
        $this->assertEquals($expected, $result);
    }
}
