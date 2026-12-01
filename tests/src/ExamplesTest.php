<?php

declare(strict_types=1);

namespace Odtphp\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The examples must run as they are, from their directory.
 *
 * Each example runs in a separate PHP process, which must print a document and
 * nothing on its error output (every notice and deprecation is reported).
 * Ported from james2001/odtphp.
 */
class ExamplesTest extends TestCase {

  private const EXAMPLES = __DIR__ . '/../../examples';

  /**
   * @return iterable<string, array{string, string, string}>
   */
  public static function exampleProvider(): iterable {
    $expected = [
      'tutorial1.php' => 'PHP: Hypertext Preprocessor',
      'tutorial2.php' => 'Anaska formation',
      'tutorial3.php' => 'MySQL',
      'tutorial4.php' => 'Article 3',
      'tutorial5.php' => 'MySQL',
      'tutorial6.php' => 'MySQL',
      'tutorial7.php' => 'PHP: Hypertext Preprocessor',
    ];
    foreach (glob(self::EXAMPLES . '/tutorial*.php') as $file) {
      yield basename($file) => [basename($file), '', $expected[basename($file)] ?? 'PHP'];
    }
    yield 'form.php' => [
      'form.php',
      '$_POST = ["invite" => "Mrs", "firstname" => "Hélène", "lastname" => "Lefèvre", "total" => "12"];',
      'Mrs Hélène Lefèvre',
    ];
  }

  /**
   * @dataProvider exampleProvider
   */
  public function testExampleOutputsADocument(string $script, string $prelude, string $expectedText): void {
    $result = $this->runPhp($prelude . ' include ' . var_export($script, TRUE) . ';');

    $this->assertSame('', $result['stderr'], 'The example should not print any error.');
    $this->assertSame(0, $result['status']);
    $this->assertStringStartsWith("PK\x03\x04", $result['stdout'], 'The example should print an ODT document.');

    $file = (string) tempnam(sys_get_temp_dir(), 'odtphp_example_');
    file_put_contents($file, $result['stdout']);
    $zip = new \ZipArchive();
    $this->assertTrue($zip->open($file));
    $content = $zip->getFromName('content.xml');
    $zip->close();
    unlink($file);
    $this->assertIsString($content, 'The document should have a content.xml.');

    $previous = libxml_use_internal_errors(TRUE);
    $loaded = (new \DOMDocument())->loadXML($content);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $this->assertTrue($loaded, 'content.xml should be well-formed.');
    $this->assertStringContainsString($expectedText, $content);
    $this->assertDoesNotMatchRegularExpression('/\[!--\s(BEGIN|END)\s/', $content, 'Every segment should be merged.');
  }

  public function testFormIsDisplayedWithoutPostedData(): void {
    $result = $this->runPhp('include "form.php";');

    $this->assertSame('', $result['stderr']);
    $this->assertSame(0, $result['status']);
    $this->assertStringContainsString('<form', $result['stdout']);
    $this->assertStringContainsString('action="form.php"', $result['stdout']);
  }

  /**
   * Run PHP code in the examples directory.
   *
   * The error log goes to /dev/null: PHP logs its startup errors there, and
   * they come from the php.ini of the host (for example "Module already
   * loaded"), not from the examples. Runtime errors still go to stderr
   * through display_errors.
   *
   * @return array{status: int, stdout: string, stderr: string}
   */
  private function runPhp(string $code): array {
    $command = [PHP_BINARY, '-d', 'error_log=/dev/null', '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-d', 'log_errors=0', '-d', 'date.timezone=UTC', '-r', $code];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::EXAMPLES);
    $this->assertIsResource($process, 'PHP should start.');
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['status' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
  }

}
