<?php

declare(strict_types=1);

namespace Odtphp\Tests;

use Odtphp\Odf;
use Odtphp\Exceptions\OdfException;
use Odtphp\Exceptions\SegmentException;
use Odtphp\Zip\PclZipProxy;
use Odtphp\Zip\PhpZipProxy;

require_once 'OdtTestCase.php';

/**
 * Regression tests for the bugs of the cybermonde/odtphp issue tracker.
 *
 * Ported from james2001/odtphp. The fixtures are in files/fixtures.
 */
class IssueTrackerRegressionTest extends OdtTestCase {

  private const FIXTURES = __DIR__ . '/files/fixtures/';

  private const MANIFEST_NS = 'urn:oasis:names:tc:opendocument:xmlns:manifest:1.0';

  /**
   * Files to delete after each test.
   *
   * @var string[]
   */
  private array $cleanup = [];

  protected function tearDown(): void {
    foreach ($this->cleanup as $path) {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * @return array<string, array{class-string}>
   */
  public static function zipProxyProvider(): array {
    return [
      'ZipArchive' => [PhpZipProxy::class],
      'PclZip' => [PclZipProxy::class],
    ];
  }

  private function tmpPath(string $suffix = ''): string {
    $path = tempnam(sys_get_temp_dir(), 'odtphp_test_');
    $this->cleanup[] = $path;
    if ($suffix !== '') {
      $path .= $suffix;
      $this->cleanup[] = $path;
    }
    return $path;
  }

  private function save(Odf $odf): string {
    $out = $this->tmpPath('.odt');
    $odf->saveToDisk($out);
    return $out;
  }

  private function zipEntry(string $odt, string $entry): string|false {
    $zip = new \ZipArchive();
    $this->assertTrue($zip->open($odt));
    $data = $zip->getFromName($entry);
    $zip->close();
    return $data;
  }

  private function assertWellFormed(string $xml): void {
    $previous = libxml_use_internal_errors(TRUE);
    $loaded = (new \DOMDocument())->loadXML($xml);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $this->assertTrue($loaded, 'The XML is not well-formed');
  }

  /**
   * Copy a fixture and replace or add entries in the copy.
   *
   * @param array<string, string> $entries
   *   Entry name => content.
   */
  private function fixtureWith(string $fixture, array $entries): string {
    $copy = $this->tmpPath('.odt');
    copy(self::FIXTURES . $fixture, $copy);
    $zip = new \ZipArchive();
    $this->assertTrue($zip->open($copy));
    foreach ($entries as $name => $content) {
      $zip->addFromString($name, $content);
    }
    $zip->close();
    return $copy;
  }

  /**
   * Full paths of the manifest entries, read with the namespace.
   *
   * @return string[]
   */
  private function manifestPaths(string $manifest): array {
    $dom = new \DOMDocument();
    $this->assertTrue($dom->loadXML($manifest));
    $paths = [];
    foreach ($dom->getElementsByTagNameNS(self::MANIFEST_NS, 'file-entry') as $entry) {
      $paths[$entry->getAttributeNS(self::MANIFEST_NS, 'full-path')] = $entry->getAttributeNS(self::MANIFEST_NS, 'media-type');
    }
    return $paths;
  }

  public function testTagsSplitByLibreOfficeAreRepaired(): void {
    $odf = new Odf(self::FIXTURES . 'split-tags.odt');
    $this->assertTrue($odf->variableExists('name'));
    $this->assertTrue($odf->segmentExists('items'));

    $odf->setVars('name', 'World');
    $items = $odf->setSegment('items');
    foreach (['first', 'second'] as $item) {
      $items->setVars('item', $item);
      $items->merge();
    }
    $odf->mergeSegment($items);
    $content = $this->zipEntry($this->save($odf), 'content.xml');

    $this->assertStringContainsString('Hello World<text:span text:style-name="T1"></text:span>!', $content);
    $this->assertStringContainsString('- first', $content);
    $this->assertStringContainsString('- second', $content);
    $this->assertStringNotContainsString('[!--', $content);
    $this->assertWellFormed($content);
  }

  public function testSegmentStaticTextStaysEscaped(): void {
    $odf = new Odf(self::FIXTURES . 'segment-entities.odt');
    $this->assertTrue($odf->segmentExists('rows'));
    $rows = $odf->setSegment('rows');
    foreach (['$10', 'C:\\1\\0'] as $price) {
      $rows->setVars('price', $price);
      $rows->merge();
    }
    $odf->mergeSegment($rows);
    $content = $this->zipEntry($this->save($odf), 'content.xml');

    $this->assertWellFormed($content);
    $this->assertStringContainsString('Q&amp;A &lt;b&gt; $10', $content);
    $this->assertStringContainsString('Q&amp;A &lt;b&gt; C:\\1\\0', $content);
  }

  public function testTemplateWithoutMetaXml(): void {
    $odf = new Odf(self::FIXTURES . 'without-meta.odt');
    $odf->setVars('title', 'No meta');
    $this->assertFalse($odf->customPropertyExists('Anything'));

    $out = $this->save($odf);
    $this->assertStringContainsString('No meta', $this->zipEntry($out, 'content.xml'));
    $this->assertFalse($this->zipEntry($out, 'meta.xml'), 'No meta.xml is added');
  }

  public function testUpdateCustomPropertyWithoutMetaXmlThrows(): void {
    $odf = new Odf(self::FIXTURES . 'without-meta.odt');
    $this->expectException(OdfException::class);
    $this->expectExceptionMessage('the document has no meta.xml');
    $odf->updateCustomProperty('Anything', 'value');
  }

  public function testVariablesOfHeadersAndFooters(): void {
    $odf = new Odf(self::FIXTURES . 'header.odt');
    $this->assertTrue($odf->variableExists('company'));

    $odf->setVars('company', 'ACME');
    $styles = $this->zipEntry($this->save($odf), 'styles.xml');

    $this->assertStringContainsString('<style:header><text:p>ACME</text:p></style:header>', $styles);
  }

  public function testManifestWithAnotherPrefix(): void {
    $odf = new Odf(self::FIXTURES . 'manifest-other-prefix.odt');
    $odf->setImage('logo', self::FIXTURES . 'images/red.png');
    $manifest = $this->zipEntry($this->save($odf), 'META-INF/manifest.xml');

    $this->assertWellFormed($manifest);
    $this->assertStringContainsString('<m:file-entry m:media-type="image/png" m:full-path="Pictures/red.png"/>', $manifest);
  }

  public function testManifestWithADefaultNamespace(): void {
    $manifest = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
      . '<manifest xmlns="' . self::MANIFEST_NS . '" xmlns:m="' . self::MANIFEST_NS . '" m:version="1.3">'
      . '<file-entry m:full-path="/" m:media-type="application/vnd.oasis.opendocument.text"/>'
      . '<file-entry m:full-path="content.xml" m:media-type="text/xml"/>'
      . '</manifest>';
    $odf = new Odf($this->fixtureWith('images.odt', ['META-INF/manifest.xml' => $manifest]));
    $odf->setImage('logo', self::FIXTURES . 'images/red.png');
    $paths = $this->manifestPaths($this->zipEntry($this->save($odf), 'META-INF/manifest.xml'));

    $this->assertSame('image/png', $paths['Pictures/red.png'] ?? NULL);
  }

  public function testManifestWithoutClosingTagThrows(): void {
    $manifest = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
      . '<manifest:manifest xmlns:manifest="' . self::MANIFEST_NS . '">';
    $odf = new Odf($this->fixtureWith('images.odt', ['META-INF/manifest.xml' => $manifest]));
    $odf->setImage('logo', self::FIXTURES . 'images/red.png');

    $this->expectException(OdfException::class);
    $this->expectExceptionMessage('no closing manifest tag');
    $this->save($odf);
  }

  public function testImageMimeTypeComesFromTheFileContent(): void {
    $odf = new Odf(self::FIXTURES . 'images.odt');
    $odf->setImage('logo', __DIR__ . '/files/images/test.jpg');
    $odf->setImage('other', self::FIXTURES . 'php.gif');
    $paths = $this->manifestPaths($this->zipEntry($this->save($odf), 'META-INF/manifest.xml'));

    $this->assertSame('image/jpeg', $paths['Pictures/test.jpg'] ?? NULL);
    $this->assertSame('image/gif', $paths['Pictures/php.gif'] ?? NULL);
  }

  /**
   * @dataProvider zipProxyProvider
   */
  public function testImagesWithTheSameNameDoNotCollide(string $zipProxy): void {
    $odf = new Odf(self::FIXTURES . 'images.odt', ['ZIP_PROXY' => $zipProxy]);
    $odf->setImage('logo', self::FIXTURES . 'images/red.png');
    $odf->setImagePixel('other', self::FIXTURES . 'images/other/red.png');
    // Saving twice must not declare the images twice.
    $this->save($odf);
    $out = $this->save($odf);

    $content = $this->zipEntry($out, 'content.xml');
    $this->assertStringContainsString('xlink:href="Pictures/red.png"', $content);
    $this->assertStringContainsString('xlink:href="Pictures/red-2.png"', $content);
    $manifest = $this->zipEntry($out, 'META-INF/manifest.xml');
    $this->assertWellFormed($manifest);
    $this->assertSame(1, substr_count($manifest, 'full-path="Pictures/red.png"'));
    $this->assertSame(1, substr_count($manifest, 'full-path="Pictures/red-2.png"'));
    $this->assertSame(file_get_contents(self::FIXTURES . 'images/red.png'), $this->zipEntry($out, 'Pictures/red.png'));
    $this->assertSame(file_get_contents(self::FIXTURES . 'images/other/red.png'), $this->zipEntry($out, 'Pictures/red-2.png'));
  }

  public function testSameImageTwiceUsesOneName(): void {
    $odf = new Odf(self::FIXTURES . 'images.odt');
    $odf->setImage('logo', self::FIXTURES . 'images/red.png');
    $odf->setImageMm('other', self::FIXTURES . 'images/../images/red.png');
    $out = $this->save($odf);

    $this->assertSame(2, substr_count($this->zipEntry($out, 'content.xml'), 'xlink:href="Pictures/red.png"'));
    $this->assertSame(1, substr_count($this->zipEntry($out, 'META-INF/manifest.xml'), 'Pictures/red'));
    $this->assertFalse($this->zipEntry($out, 'Pictures/red-2.png'));
  }

  public function testImageDoesNotReplaceAPictureOfTheTemplate(): void {
    $manifest = $this->zipEntry(self::FIXTURES . 'images.odt', 'META-INF/manifest.xml');
    $manifest = str_replace('</manifest:manifest>', '<manifest:file-entry manifest:full-path="Pictures/red.png" manifest:media-type="image/gif"/></manifest:manifest>', $manifest);
    $template = $this->fixtureWith('images.odt', [
      'META-INF/manifest.xml' => $manifest,
      'Pictures/red.png' => file_get_contents(self::FIXTURES . 'php.gif'),
    ]);
    $odf = new Odf($template);
    $odf->setImage('logo', self::FIXTURES . 'images/red.png');
    $out = $this->save($odf);

    $this->assertStringContainsString('xlink:href="Pictures/red-2.png"', $this->zipEntry($out, 'content.xml'));
    $this->assertSame(file_get_contents(self::FIXTURES . 'php.gif'), $this->zipEntry($out, 'Pictures/red.png'));
    $this->assertSame(file_get_contents(self::FIXTURES . 'images/red.png'), $this->zipEntry($out, 'Pictures/red-2.png'));
  }

  /**
   * @dataProvider zipProxyProvider
   */
  public function testImagesInARepeatedSegment(string $zipProxy): void {
    $odf = new Odf(self::FIXTURES . 'segment-images.odt', ['ZIP_PROXY' => $zipProxy]);
    $rows = $odf->setSegment('rows');
    foreach (['one', 'two', 'three'] as $name) {
      $rows->setVars('name', $name);
      $rows->setImage('pic', self::FIXTURES . 'images/red.png');
      $rows->merge();
    }
    $odf->mergeSegment($rows);
    $out = $this->save($odf);

    $content = $this->zipEntry($out, 'content.xml');
    $this->assertWellFormed($content);
    $this->assertSame(3, substr_count($content, 'xlink:href="Pictures/red.png"'));
    $this->assertSame(1, substr_count($this->zipEntry($out, 'META-INF/manifest.xml'), 'Pictures/red.png'));
  }

  public function testSegmentImagesWithTheSameNameDoNotCollide(): void {
    $odf = new Odf(self::FIXTURES . 'segment-images.odt');
    $rows = $odf->setSegment('rows');
    foreach (['images/red.png', 'images/other/red.png'] as $image) {
      $rows->setVars('name', $image);
      $rows->setImage('pic', self::FIXTURES . $image);
      $rows->merge();
    }
    $odf->mergeSegment($rows);
    $out = $this->save($odf);

    $this->assertStringContainsString('xlink:href="Pictures/red-2.png"', $this->zipEntry($out, 'content.xml'));
    $this->assertSame(file_get_contents(self::FIXTURES . 'images/red.png'), $this->zipEntry($out, 'Pictures/red.png'));
    $this->assertSame(file_get_contents(self::FIXTURES . 'images/other/red.png'), $this->zipEntry($out, 'Pictures/red-2.png'));
  }

  /**
   * @return array<string, array{string, int|null, int|null, string}>
   */
  public static function aspectRatioProvider(): array {
    return [
      'setImage, width only' => ['setImage', 4, NULL, 'cm'],
      'setImage, height only' => ['setImage', NULL, 4, 'cm'],
      'setImageMm, width only' => ['setImageMm', 40, NULL, 'mm'],
      'setImageMm, height only' => ['setImageMm', NULL, 40, 'mm'],
      'setImagePixel, width only' => ['setImagePixel', 100, NULL, 'mm'],
      'setImagePixel, height only' => ['setImagePixel', NULL, 100, 'mm'],
      'Segment::setImage, width only' => ['segment', 4, NULL, 'cm'],
      'Segment::setImage, height only' => ['segment', NULL, 4, 'cm'],
    ];
  }

  /**
   * @dataProvider aspectRatioProvider
   */
  public function testMissingSizeKeepsTheAspectRatio(string $method, ?int $width, ?int $height, string $unit): void {
    $image = self::FIXTURES . 'php.gif';
    [$pixelWidth, $pixelHeight] = getimagesize($image);
    if ($method === 'segment') {
      $odf = new Odf(self::FIXTURES . 'segment-images.odt');
      $rows = $odf->setSegment('rows');
      $rows->setVars('name', 'x');
      $rows->setImage('pic', $image, -1, $width, $height);
      $rows->merge();
      $odf->mergeSegment($rows);
    }
    else {
      $odf = new Odf(self::FIXTURES . 'images.odt');
      $odf->setVars('other', '');
      $odf->$method('logo', $image, -1, $width, $height);
    }
    $content = $this->zipEntry($this->save($odf), 'content.xml');

    $this->assertWellFormed($content);
    $this->assertMatchesRegularExpression('/svg:width="([0-9.]+)' . $unit . '" svg:height="([0-9.]+)' . $unit . '"/', $content);
    preg_match('/svg:width="([0-9.]+)' . $unit . '" svg:height="([0-9.]+)' . $unit . '"/', $content, $m);
    $this->assertEqualsWithDelta($pixelWidth / $pixelHeight, (float) $m[1] / (float) $m[2], 0.01);
    if ($width !== NULL) {
      $this->assertStringContainsString('svg:width="' . ($method === 'setImagePixel' ? number_format($width * 25.4 / 96, 2, '.', '') : ($method === 'setImageMm' ? number_format($width, 2, '.', '') : $width)) . $unit . '"', $content);
    }
  }

  public function testPageAnchoringWithoutOffsetsUsesZero(): void {
    $odf = new Odf(self::FIXTURES . 'images.odt');
    $odf->setImage('logo', self::FIXTURES . 'images/red.png', 2);
    $odf->setVars('other', '');
    $content = $this->zipEntry($this->save($odf), 'content.xml');
    $this->assertStringContainsString('text:anchor-type="page" text:anchor-page-number="2" svg:x="0cm" svg:y="0cm"', $content);

    $odf = new Odf(self::FIXTURES . 'segment-images.odt');
    $rows = $odf->setSegment('rows');
    $rows->setVars('name', 'x');
    $rows->setImage('pic', self::FIXTURES . 'images/red.png', 2);
    $rows->merge();
    $odf->mergeSegment($rows);
    $content = $this->zipEntry($this->save($odf), 'content.xml');
    $this->assertStringContainsString('text:anchor-type="page" text:anchor-page-number="2" svg:x="0cm" svg:y="0cm"', $content);
  }

  public function testSetImageAcceptsFloatSizes(): void {
    $odf = new Odf(self::FIXTURES . 'images.odt');
    $odf->setVars('other', '');
    $odf->setImage('logo', self::FIXTURES . 'php.gif', 1, 1.5, NULL, 0.5, 2.25);
    $content = $this->zipEntry($this->save($odf), 'content.xml');

    $this->assertWellFormed($content);
    $this->assertStringContainsString('svg:x="0.5cm" svg:y="2.25cm" svg:width="1.5cm"', $content);
  }

  /**
   * @return array<string, array{string}>
   */
  public static function imageSetterProvider(): array {
    return [
      'setImage' => ['setImage'],
      'setImageMm' => ['setImageMm'],
      'setImagePixel' => ['setImagePixel'],
    ];
  }

  /**
   * @dataProvider imageSetterProvider
   */
  public function testImageForAnUnknownVariableIsNotSaved(string $method): void {
    $odf = new Odf(self::FIXTURES . 'images.odt');
    try {
      $odf->$method('missing', self::FIXTURES . 'images/red.png');
      $this->fail('Expected OdfException for an unknown variable');
    }
    catch (OdfException $e) {
      $this->assertSame('var missing not found in the document', $e->getMessage());
    }
    $out = $this->save($odf);

    $this->assertFalse($this->zipEntry($out, 'Pictures/red.png'));
    $this->assertStringNotContainsString('Pictures/red.png', $this->zipEntry($out, 'META-INF/manifest.xml'));
  }

  public function testSegmentImageForAnUnknownVariableIsNotSaved(): void {
    $odf = new Odf(self::FIXTURES . 'segment-images.odt');
    $rows = $odf->setSegment('rows');
    try {
      $rows->setImage('missing', self::FIXTURES . 'images/red.png');
      $this->fail('Expected SegmentException for an unknown variable');
    }
    catch (SegmentException $e) {
      $this->assertSame('var missing not found in rows', $e->getMessage());
    }
    $rows->setVars('name', 'x');
    $rows->merge();
    $odf->mergeSegment($rows);
    $out = $this->save($odf);

    $this->assertFalse($this->zipEntry($out, 'Pictures/red.png'));
    $this->assertStringNotContainsString('Pictures/red.png', $this->zipEntry($out, 'META-INF/manifest.xml'));
  }

  /**
   * @dataProvider zipProxyProvider
   */
  public function testNoNoticeNorDeprecation(string $zipProxy): void {
    $errors = [];
    set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$errors): bool {
      $errors[] = "$message at $file:$line";
      return TRUE;
    });
    $previous = error_reporting(-1);
    try {
      $odf = new Odf(self::FIXTURES . 'nested-segments.odt', ['ZIP_PROXY' => $zipProxy]);
      $odf->setVars('titre', "Caf\xE9", TRUE, 'ISO-8859-1');
      $categories = $odf->setSegment('categories');
      foreach ($categories as $child) {
        $child->getName();
      }
      $categories->setVars('TitreCategorie', 'Category');
      $categories->articles->titreArticle('Article');
      $categories->articles->date(NULL);
      $categories->articles->merge();
      $categories->commentaires->texteCommentaire('Comment');
      $categories->commentaires->merge();
      $categories->merge();
      $odf->mergeSegment($categories);
      $out = $this->save($odf);

      $odf = new Odf(self::FIXTURES . 'segment-images.odt', ['ZIP_PROXY' => $zipProxy]);
      $rows = $odf->setSegment('rows');
      $rows->setVars('name', 'Name');
      $rows->setImage('pic', self::FIXTURES . 'images/red.png');
      $rows->merge();
      $odf->mergeSegment($rows);
      $this->save($odf);
    }
    finally {
      error_reporting($previous);
      restore_error_handler();
    }

    $this->assertSame([], $errors);
    $content = $this->zipEntry($out, 'content.xml');
    $this->assertStringContainsString('Article', $content);
    $this->assertStringContainsString('Café', $content);
  }

  public function testPclZipDoesNotWriteInTheWorkingDirectory(): void {
    $directory = sys_get_temp_dir() . '/odtphp_cwd_' . uniqid();
    mkdir($directory);
    $cwd = (string) getcwd();
    chdir($directory);
    chmod($directory, 0555);
    try {
      $odf = new Odf(self::FIXTURES . 'segment-images.odt', ['ZIP_PROXY' => PclZipProxy::class]);
      $rows = $odf->setSegment('rows');
      $rows->setVars('name', 'Name');
      $rows->setImage('pic', self::FIXTURES . 'images/red.png');
      $rows->merge();
      $odf->mergeSegment($rows);
      $out = $this->save($odf);
    }
    finally {
      chdir($cwd);
      chmod($directory, 0755);
      $left = array_values(array_diff((array) scandir($directory), ['.', '..']));
      foreach ($left as $file) {
        unlink($directory . '/' . $file);
      }
      rmdir($directory);
    }

    $this->assertSame([], $left);
    $this->assertSame(rtrim(sys_get_temp_dir(), '/') . '/', PCLZIP_TEMPORARY_DIR);
    $this->assertStringContainsString('Pictures/red.png', $this->zipEntry($out, 'META-INF/manifest.xml'));
  }

}
