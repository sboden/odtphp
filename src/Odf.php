<?php

declare(strict_types=1);

namespace Odtphp;

use Odtphp\Exceptions\OdfException;
use Odtphp\Zip\PclZipProxy;
use Odtphp\Zip\PhpZipProxy;
use Odtphp\Zip\ZipInterface;
use Odtphp\Segment;

/**
 * ODT (OpenDocument Text) templating class.
 *
 * This class provides functionality to generate and manipulate ODT documents
 * through templating. It supports variable substitution, segment management,
 * and image handling within ODT files.
 *
 * @license GPL
 * @copyright 2008 - Julien Pauli - Cyril PIERRE de GEYER - Anaska
 */
class Odf {
  /**
   * Zip file handler.
   *
   * @var \Odtphp\Zip\ZipInterface
   */
  protected ZipInterface $file;

  /**
   * Conversion ratio from pixels to centimeters.
   */
  protected const PIXEL_TO_CM = 0.026458333;

  /**
   * Default configuration values.
   *
   * @var array<string, mixed>
   */
  protected array $config = [
        'ZIP_PROXY' => PhpZipProxy::class,
        'DELIMITER_LEFT' => '{',
        'DELIMITER_RIGHT' => '}',
        'PATH_TO_TMP' => NULL
    ];

  /**
   * Content of the content.xml file.
   */
  protected string $contentXml = '';

  /**
   * Content of the manifest.xml file.
   */
  protected string $manifestXml = '';

  /**
   * Content of the styles.xml file.
   */
  protected string $stylesXml = '';

  /**
   * Content of the meta.xml file.
   */
  protected string $metaXml = '';

  /**
   * Temporary file path.
   */
  protected string $tmpfile = '';

  /**
   * Array of images used in the document.
   *
   * @var array<string, mixed>
   */
  protected array $images = [];

  /**
   * Template variables.
   *
   * @var array<string, mixed>
   */
  protected array $vars = [];

  /**
   * Manifest variables for image tracking.
   *
   * @var array<int, string>
   */
  protected array $manifestVars = [];

  /**
   * Document segments.
   *
   * @var array<string, Segment>
   */
  protected array $segments = [];

  /**
   * Name in Pictures/ of each registered image, keyed by its real path.
   *
   * @var array<string, string>
   */
  protected array $imageNames = [];

  /**
   * MIME type of each registered image, keyed by its name in Pictures/.
   *
   * @var array<string, string>
   */
  protected array $imageTypes = [];

  /**
   * Whether meta.xml has been modified and needs writing on save.
   */
  protected bool $metaDirty = FALSE;

  /**
   * Initialize ODT document handling.
   *
   * @param string $filename
   *   Path to the ODT template file to process.
   * @param array<string, mixed> $config
   *   Configuration options for document processing.
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   When the ODT file cannot be initialized or processed.
   */
  public function __construct(
    protected readonly string $filename,
    array $config = [],
  ) {
    // Merge and validate configuration.
    $this->config = $this->mergeConfig($config);

    // Set default temporary directory if not provided.
    if ($this->config['PATH_TO_TMP'] === NULL) {
      $this->config['PATH_TO_TMP'] = sys_get_temp_dir();
    }

    // Validate configuration components.
    $this->validateTemporaryDirectory();
    $zipProxyClass = $this->validateZipProxy();

    // Process file.
    $this->processZipFile($zipProxyClass);
  }

  /**
   * Merge configuration options.
   *
   * @param array<string, mixed> $config
   *   User-provided configuration.
   *
   * @return array<string, mixed>
   *   Configuration array with user values merged over defaults.
   */
  private function mergeConfig(array $config): array {
    return array_replace($this->config, $config);
  }

  /**
   * Validate temporary directory configuration.
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   If the temporary directory is invalid or inaccessible.
   */
  private function validateTemporaryDirectory(): void {
    $path = $this->config['PATH_TO_TMP'];

    if (!is_string($path)) {
      throw new OdfException('Temporary directory path must be a string');
    }

    $path = rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

    if (!is_dir($path)) {
      throw new OdfException('Temporary directory does not exist');
    }

    if (!is_writable($path)) {
      throw new OdfException('Temporary directory is not writable');
    }

    $this->config['PATH_TO_TMP'] = $path;
  }

  /**
   * Validate ZIP proxy configuration.
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   If the ZIP proxy class is invalid or does not implement the required interface.
   *
   * @return class-string<\Odtphp\Zip\ZipInterface>
   *   The validated ZIP proxy class.
   */
  private function validateZipProxy(): string {
    $zipProxyClass = $this->config['ZIP_PROXY'];

    if (!class_exists($zipProxyClass)) {
      throw new OdfException("ZIP proxy class does not exist: $zipProxyClass");
    }

    if (!is_subclass_of($zipProxyClass, ZipInterface::class)) {
      throw new OdfException("$zipProxyClass must implement ZipInterface");
    }

    return $zipProxyClass;
  }

  /**
   * Process the ZIP file and extract necessary XML contents.
   *
   * @param class-string<\Odtphp\Zip\ZipInterface> $zipHandlerClass
   *   The validated ZIP proxy class.
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   If the file cannot be processed or XML contents cannot be extracted.
   *
   * @return void
   *   Processes the ZIP file and extracts required XML contents.
   */
  private function processZipFile(string $zipHandlerClass): void {
    // Validate file existence.
    if (!file_exists($this->filename)) {
      throw new OdfException("File '{$this->filename}' does not exist");
    }

    // Create ZIP handler.
    $this->file = new $zipHandlerClass();

    // Open ZIP file.
    if ($this->file->open($this->filename) !== TRUE) {
      throw new OdfException("Error opening file '{$this->filename}'");
    }

    // Extract XML contents.
    $this->extractXmlContents();

    // Close the ZIP file.
    $this->file->close();

    // Create a temporary copy of the file.
    $this->createTemporaryFileCopy();

    // Process row segments.
    $this->moveRowSegments();
  }

  /**
   * Extract XML contents from the ZIP file.
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   If XML content extraction fails or required files are missing.
   *
   * @return void
   *   Extracts and stores XML content from the ODT file.
   */
  private function extractXmlContents(): void {
    // Extract content.xml.
    $contentXml = $this->file->getFromName('content.xml');
    if ($contentXml === FALSE) {
      throw new OdfException("Error during content.xml extraction");
    }
    $this->contentXml = TemplateCleaner::clean($contentXml, $this->config['DELIMITER_LEFT'], $this->config['DELIMITER_RIGHT']);

    // Extract manifest.xml.
    $manifestXml = $this->file->getFromName('META-INF/manifest.xml');
    if ($manifestXml === FALSE) {
      throw new OdfException("Error during manifest.xml extraction");
    }
    $this->manifestXml = $manifestXml;

    // Extract styles.xml.
    $stylesXml = $this->file->getFromName('styles.xml');
    if ($stylesXml === FALSE) {
      throw new OdfException("Error during styles.xml extraction");
    }
    $this->stylesXml = TemplateCleaner::clean($stylesXml, $this->config['DELIMITER_LEFT'], $this->config['DELIMITER_RIGHT']);

    // Extract meta.xml. It is optional in the ODF specification.
    $metaXml = $this->file->getFromName('meta.xml');
    $this->metaXml = $metaXml === FALSE ? '' : $metaXml;
  }

  /**
   * Create a temporary copy of the file for processing.
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   If the temporary file cannot be created or copied.
   *
   * @return void
   *   Creates a temporary copy of the ODT file.
   */
  private function createTemporaryFileCopy(): void {
    $tmpfile = tempnam($this->config['PATH_TO_TMP'], 'odtphp_');
    if ($tmpfile === FALSE) {
      throw new OdfException('Error creating temporary file');
    }
    $this->tmpfile = $tmpfile;
    if (!copy($this->filename, $this->tmpfile)) {
      throw new OdfException("Failed to create temporary copy of '{$this->filename}'");
    }
  }

  /**
   * Delete the temporary file when the object is destroyed.
   *
   * @return void
   *   Cleans up temporary files used during processing.
   */
  public function __destruct() {
    if (file_exists($this->tmpfile)) {
      unlink($this->tmpfile);
    }
  }

  /**
   * Assign a template variable.
   *
   * @param string $key
   *   Name of the variable within the template.
   * @param string $value
   *   Replacement value for the variable.
   * @param bool $encode
   *   Whether to encode special XML characters for safe XML output.
   * @param string $charset
   *   Character set encoding of the input value (defaults to UTF-8).
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   When the variable is not found in the document.
   *
   * @return $this
   *   The current ODT object for method chaining.
   */
  public function setVars(string $key, string|null $value, bool $encode = TRUE, string $charset = 'UTF-8'): self {
    $this->assertVariableExists($key);
    $tag = $this->config['DELIMITER_LEFT'] . $key . $this->config['DELIMITER_RIGHT'];

    // Convert to UTF-8 first: htmlspecialchars() below expects UTF-8 input.
    if ($charset !== 'UTF-8') {
      $value = mb_convert_encoding($value ?? '', 'UTF-8', $charset);
      if ($value === FALSE) {
        throw new OdfException("Could not convert the value of $key from $charset to UTF-8");
      }
    }

    // Handle encoding.
    $value = $encode ? $this->recursiveHtmlspecialchars($value) : ($value ?? '');

    $this->vars[$tag] = str_replace("\n", "<text:line-break/>", $value);
    return $this;
  }

  /**
   * Set the value of a variable in a template.
   *
   * @param string $key
   *   Name of the variable within the template.
   * @param string $value
   *   Replacement value for the variable.
   * @param bool $encode
   *   Whether to encode special XML characters for safe XML output.
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   When the variable is not found in the document.
   *
   * @return $this
   *   The current ODT object for method chaining.
   */
  public function setVariable(string $key, string|null $value, bool $encode = TRUE): self {
    return $this->setVars($key, $value, $encode);
  }

  /**
   * Check if a variable exists in the template.
   *
   * @param string $key
   *   Name of the variable to check for in the template.
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   When the variable check operation fails.
   *
   * @return bool
   *   TRUE if the variable exists in the document, FALSE otherwise.
   */
  public function variableExists(string $key): bool {
    $tag = $this->config['DELIMITER_LEFT'] . $key . $this->config['DELIMITER_RIGHT'];
    return str_contains($this->contentXml, $tag) || str_contains($this->stylesXml, $tag);
  }

  /**
   * Throw an exception when a variable is not in the document.
   *
   * @param string $key
   *   Name of the variable.
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   When the variable is not found.
   */
  private function assertVariableExists(string $key): void {
    if (!$this->variableExists($key)) {
      throw new OdfException("var $key not found in the document");
    }
  }

  /**
   * Assign a template variable as a picture.
   *
   * @param string $key
   *   Name of the variable within the template.
   * @param string $value
   *   Absolute or relative path to the picture file.
   * @param int $page
   *   Page number to anchor the image to (-1 for as-char anchoring).
   * @param int|float|null $width
   *   Width of the picture in cm. When only the height is given, the width
   *   keeps the aspect ratio. When both are empty, the original size is used.
   * @param int|float|null $height
   *   Height of the picture in cm. When only the width is given, the height
   *   keeps the aspect ratio. When both are empty, the original size is used.
   * @param int|float|null $offsetX
   *   Horizontal offset in cm (ignored if $page is -1, 0 if null).
   * @param int|float|null $offsetY
   *   Vertical offset in cm (ignored if $page is -1, 0 if null).
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   When the image cannot be added or processed.
   *
   * @return $this
   *   The current ODT object for method chaining.
   */
  public function setImage(string $key, string $value, int $page = -1, int|float|null $width = NULL, int|float|null $height = NULL, int|float|null $offsetX = NULL, int|float|null $offsetY = NULL): self {
    $this->assertVariableExists($key);
    [$file, $size] = $this->registerImage($value);
    $filename = pathinfo($file, PATHINFO_FILENAME);
    $filenameSafe = htmlspecialchars($filename, ENT_QUOTES | ENT_XML1, 'UTF-8');
    $fileSafe = htmlspecialchars($file, ENT_QUOTES | ENT_XML1, 'UTF-8');
    if (!$width && !$height) {
      [$width, $height] = $size;
      $width = $width * $this->getPixelToCm();
      $height = $height * $this->getPixelToCm();
    }
    elseif (!$height) {
      $height = $width * $size[1] / $size[0];
    }
    elseif (!$width) {
      $width = $height * $size[0] / $size[1];
    }
    $offsetX ??= 0;
    $offsetY ??= 0;
    $anchor = $page === -1 ? 'text:anchor-type="as-char"' : "text:anchor-type=\"page\" text:anchor-page-number=\"{$page}\" svg:x=\"{$offsetX}cm\" svg:y=\"{$offsetY}cm\"";
    $xml = <<<IMG
<draw:frame draw:style-name="fr1" draw:name="$filenameSafe" {$anchor} svg:width="{$width}cm" svg:height="{$height}cm" draw:z-index="3"><draw:image xlink:href="Pictures/$fileSafe" xlink:type="simple" xlink:show="embed" xlink:actuate="onLoad"/></draw:frame>
IMG;

    $this->images[$value] = $file;
    if (!in_array($file, $this->manifestVars, TRUE)) {
      $this->manifestVars[] = $file;
    }
    $this->setVars($key, $xml, FALSE);
    return $this;
  }

  /**
   * Assign a template variable as a picture using millimeter measurements.
   *
   * @param string $key
   *   Name of the variable within the template.
   * @param string $value
   *   Path to the picture.
   * @param int $page
   *   Page number to anchor the image to (-1 for as-char anchoring)
   * @param float|null $width
   *   Width of the picture in millimeters (null to keep the aspect ratio, or
   *   the original size when the height is also null)
   * @param float|null $height
   *   Height of the picture in millimeters (null to keep the aspect ratio, or
   *   the original size when the width is also null)
   * @param float $offsetX
   *   Horizontal offset in millimeters (ignored if $page is -1)
   * @param float $offsetY
   *   Vertical offset in millimeters (ignored if $page is -1)
   *
   * @throws \Odtphp\Exceptions\OdfException
   *
   * @return Odf
   *   The Odf document so you can chain functions.
   */
  public function setImageMm(string $key, string $value, int $page = -1, float|null $width = NULL, float|null $height = NULL, float $offsetX = 0, float $offsetY = 0): self {
    $this->assertVariableExists($key);
    [$file, $size] = $this->registerImage($value);
    $filename = pathinfo($file, PATHINFO_FILENAME);
    $filenameSafe = htmlspecialchars($filename, ENT_QUOTES | ENT_XML1, 'UTF-8');
    $fileSafe = htmlspecialchars($file, ENT_QUOTES | ENT_XML1, 'UTF-8');

    if (!$width && !$height) {
      // Convert pixels to mm (1 inch = 25.4 mm, 1 inch = 96 pixels)
      $mmPerPixel = 25.4 / 96;
      $width = $size[0] * $mmPerPixel;
      $height = $size[1] * $mmPerPixel;
    }
    elseif (!$height) {
      $height = $width * $size[1] / $size[0];
    }
    elseif (!$width) {
      $width = $height * $size[0] / $size[1];
    }

    // Format to 2 decimal places.
    $width = number_format((float) $width, 2, '.', '');
    $height = number_format((float) $height, 2, '.', '');
    $offsetX = number_format($offsetX, 2, '.', '');
    $offsetY = number_format($offsetY, 2, '.', '');

    $anchor = $page === -1 ? 'text:anchor-type="as-char"' :
        "text:anchor-type=\"page\" text:anchor-page-number=\"{$page}\" svg:x=\"{$offsetX}mm\" svg:y=\"{$offsetY}mm\"";

    $xml = <<<IMG
<draw:frame draw:style-name="fr1" draw:name="$filenameSafe" {$anchor} svg:width="{$width}mm" svg:height="{$height}mm" draw:z-index="3"><draw:image xlink:href="Pictures/$fileSafe" xlink:type="simple" xlink:show="embed" xlink:actuate="onLoad"/></draw:frame>
IMG;

    $this->images[$value] = $file;
    if (!in_array($file, $this->manifestVars, TRUE)) {
      $this->manifestVars[] = $file;
    }
    $this->setVars($key, $xml, FALSE);
    return $this;
  }

  /**
   * Assign a template variable as a picture using pixel measurements.
   *
   * @param string $key
   *   Name of the variable within the template.
   * @param string $value
   *   Path to the picture.
   * @param int $page
   *   Page number to anchor the image to (-1 for as-char anchoring)
   * @param float|null $width
   *   Width of the picture in pixels (null to keep the aspect ratio, or the
   *   original size when the height is also null)
   * @param float|null $height
   *   Height of the picture in pixels (null to keep the aspect ratio, or the
   *   original size when the width is also null)
   * @param int $offsetX
   *   Horizontal offset in pixels (ignored if $page is -1)
   * @param int $offsetY
   *   Vertical offset in pixels (ignored if $page is -1)
   *
   * @throws \Odtphp\Exceptions\OdfException
   *
   * @return Odf
   *   The Odf document so you can chain functions.
   */
  public function setImagePixel(string $key, string $value, int $page = -1, float|null $width = NULL, float|null $height = NULL, int $offsetX = 0, int $offsetY = 0): self {
    $this->assertVariableExists($key);
    [$file, $size] = $this->registerImage($value);
    $filename = pathinfo($file, PATHINFO_FILENAME);
    $filenameSafe = htmlspecialchars($filename, ENT_QUOTES | ENT_XML1, 'UTF-8');
    $fileSafe = htmlspecialchars($file, ENT_QUOTES | ENT_XML1, 'UTF-8');

    if (!$width && !$height) {
      [$width, $height] = $size;
    }
    elseif (!$height) {
      $height = $width * $size[1] / $size[0];
    }
    elseif (!$width) {
      $width = $height * $size[0] / $size[1];
    }

    // Convert pixels to mm (1 inch = 25.4 mm, 1 inch = 96 pixels)
    $mmPerPixel = 25.4 / 96;
    $widthMm = (float) $width * $mmPerPixel;
    $heightMm = (float) $height * $mmPerPixel;
    $offsetXMm = $offsetX * $mmPerPixel;
    $offsetYMm = $offsetY * $mmPerPixel;

    // Format to 2 decimal places.
    $widthMm = number_format($widthMm, 2, '.', '');
    $heightMm = number_format($heightMm, 2, '.', '');
    $offsetXMm = number_format($offsetXMm, 2, '.', '');
    $offsetYMm = number_format($offsetYMm, 2, '.', '');

    $anchor = $page === -1 ? 'text:anchor-type="as-char"' :
        "text:anchor-type=\"page\" text:anchor-page-number=\"{$page}\" svg:x=\"{$offsetXMm}mm\" svg:y=\"{$offsetYMm}mm\"";

    $xml = <<<IMG
<draw:frame draw:style-name="fr1" draw:name="$filenameSafe" {$anchor} svg:width="{$widthMm}mm" svg:height="{$heightMm}mm" draw:z-index="3"><draw:image xlink:href="Pictures/$fileSafe" xlink:type="simple" xlink:show="embed" xlink:actuate="onLoad"/></draw:frame>
IMG;

    $this->images[$value] = $file;
    if (!in_array($file, $this->manifestVars, TRUE)) {
      $this->manifestVars[] = $file;
    }
    $this->setVars($key, $xml, FALSE);
    return $this;
  }

  /**
   * Move segment tags for lines of tables.
   *
   * Called automatically within the constructor.
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   When the regular expression fails.
   *
   * @return void
   *   Modifies the internal XML content by moving segment tags.
   */
  private function moveRowSegments(): void {
    // Single-pass: match table rows that directly contain a row.* segment tag
    // and move the BEGIN/END markers outside the row in one regex sweep.
    // Groups: (1) row attributes  (2) content before BEGIN  (3) full segment
    // name e.g. "row.myTable"  (4) content between BEGIN and END  (5) content
    // after END marker (before </table:table-row>).
    // Group 2 can hold complete nested rows, but no other row tag, so that the
    // match starts at the row that holds the BEGIN marker and not at an earlier
    // row of the document. An empty row (<table:table-row/>) cannot start a
    // match. Group 2 is possessive, to limit backtracking on large rows.
    $text = '[^<\[]++|<(?!/?table:table-row(?![\w-]))|\[(?!!--\sBEGIN\srow.[\S]*\s--\])';
    $pattern = '#<table:table-row(?![\w-])([^>]*)(?<!/)>((?:' . $text . '|(?&row))*+)\[!--\sBEGIN\s(row.[\S]*)\s--\](.*)\[!--\sEND\s\3\s--\](.*)</table:table-row>'
      . '(?(DEFINE)(?<row><table:table-row(?![\w-])(?:[^>]*/>|[^>]*>(?:' . $text . '|(?&row))*+</table:table-row>)))#smU';
    $result = preg_replace_callback(
      $pattern,
      static function (array $m): string {
        $segName = str_replace('row.', '', $m[3]);
        return '[!-- BEGIN ' . $segName . ' --]'
          . '<table:table-row' . $m[1] . '>' . $m[2] . $m[4] . $m[5] . '</table:table-row>'
          . '[!-- END ' . $segName . ' --]';
      },
      $this->contentXml
    );
    if ($result === NULL) {
      throw new OdfException('Could not move row segments: ' . preg_last_error_msg());
    }
    $this->contentXml = $result;
  }

  /**
   * Merge template variables.
   *
   * Called automatically for a save operation.
   *
   * @return void
   *   Processes and updates the internal XML content with merged variables.
   */
  private function parse(): void {
    $this->contentXml = str_replace(array_keys($this->vars), array_values($this->vars), $this->contentXml);
    $this->stylesXml  = str_replace(array_keys($this->vars), array_values($this->vars), $this->stylesXml);
  }

  /**
   * Add the merged segment to the document.
   *
   * @param \Odtphp\Segment $segment
   *   The segment to merge.
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   When the segment cannot be merged or has not been set.
   *
   * @return $this
   *   The current ODT object instance.
   */
  public function mergeSegment(Segment $segment): self {
    if (!array_key_exists($segment->getName(), $this->segments)) {
      throw new OdfException($segment->getName() . ' cannot be parsed, has it been set yet?');
    }
    $string = preg_quote($segment->getName(), '@');
    $reg = '@\[!--\sBEGIN\s' . $string . '\s--\](.*)\[!--.+END\s' . $string . '\s--\]@smU';
    // A callback, so that $n and \n in segment values are not read as backreferences.
    $parsed = $segment->getXmlParsed();
    $result = preg_replace_callback($reg, static fn(): string => $parsed, $this->contentXml);
    if ($result === NULL) {
      throw new OdfException($segment->getName() . ' cannot be merged: ' . preg_last_error_msg());
    }
    $this->contentXml = $result;
    foreach ($segment->getManifestVars() as $val) {
      // Copy all segment image names into current array.
      $this->manifestVars[] = $val;
    }
    // Collect segment images so saveInternal() can batch-add them to the ZIP
    // instead of opening/closing the archive on every merge() call.
    $this->images += $segment->getImages();
    return $this;
  }

  /**
   * Display all the current template variables.
   *
   * @return string
   *   The formatted string containing all template variables.
   */
  public function printVars(): string {
    return print_r('<pre>' . print_r($this->vars, TRUE) . '</pre>', TRUE);
  }

  /**
   * Display the XML content of the file from ODT document as it is at the moment.
   *
   * @return string
   *   The XML content of the ODT document.
   */
  public function __toString(): string {
    return $this->contentXml;
  }

  /**
   * Display loop segments declared with setSegment().
   *
   * @return string
   *   Space-separated list of declared segments.
   */
  public function printDeclaredSegments(): string {
    return '<pre>' . print_r(implode(' ', array_keys($this->segments)), TRUE) . '</pre>';
  }

  /**
   * Check if the specified segment exists in the document.
   *
   * @param string $segment
   *   The name of the segment to check.
   *
   * @return bool
   *   TRUE when segment exists, FALSE otherwise.
   */
  public function segmentExists(string $segment): bool {
    $safe = preg_quote($segment, '#');
    $reg = "#\[!--\sBEGIN\s$safe\s--](.*?)\[!--\sEND\s$safe\s--]#smU";
    // The XML is not decoded: "&amp;" or "&lt;" in the segment must stay escaped.
    return preg_match($reg, $this->contentXml, $m) != 0;
  }

  /**
   * Declare a segment in order to use it in a loop.
   *
   * @param string $segment
   *   The name of the segment to declare.
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   When the segment cannot be found in the document.
   *
   * @return \Odtphp\Segment
   *   The requested segment object for use in a loop.
   */
  public function setSegment(string $segment): Segment {
    if (array_key_exists($segment, $this->segments)) {
      return $this->segments[$segment];
    }
    $safe = preg_quote($segment, '#');
    $reg = "#\[!--\sBEGIN\s$safe\s--\](.*?)\[!--\sEND\s$safe\s--\]#smU";
    // The XML is not decoded: "&amp;" or "&lt;" in the segment must stay escaped.
    if (preg_match($reg, $this->contentXml, $m) == 0) {
      throw new OdfException("'$segment' segment not found in the document");
    }
    $this->segments[$segment] = new Segment($segment, $m[1], $this);
    return $this->segments[$segment];
  }

  /**
   * Save the ODT file to disk.
   *
   * @param string|null $file
   *   Name of the desired file. If null, uses the original filename.
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   When the file cannot be saved to disk.
   *
   * @return void
   *   Saves the ODT file to the specified location.
   */
  public function saveToDisk(string|null $file = NULL): void {
    $this->saveInternal();
    if ($file === NULL) {
      $file = $this->filename;
    }
    if (!copy($this->tmpfile, $file)) {
      throw new OdfException("Failed to save document to '$file'");
    }
  }

  /**
   * Export the file as an attached file via HTTP.
   *
   * @param string $name
   *   Optional name for the downloaded file.
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   When the file cannot be exported or sent via HTTP.
   *
   * @return void
   *   Sends the ODT file as an HTTP attachment.
   */
  public function exportAsAttachedFile(string $name = ""): void {
    $this->saveInternal();
    if (empty($name)) {
      $name = basename($this->filename);
    }
    // ASCII fallback strips chars that break the quoted-string token; the
    // RFC 5987 filename* parameter carries the full UTF-8 name for modern
    // clients, so both old and new browsers get something sensible.
    $safe = str_replace(['"', '\\', "\r", "\n"], '', $name);
    header('Content-type: application/vnd.oasis.opendocument.text');
    header('Content-Disposition: attachment; filename="' . $safe . '"; filename*=UTF-8\'\'' . rawurlencode($name));
    readfile($this->tmpfile);
  }

  /**
   * Save internal ODT file state.
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   When the internal file state cannot be saved.
   *
   * @return void
   *   Updates the internal ODT file state with current changes.
   */
  private function saveInternal(): void {
    // Build manifest entries for all images before the archive is opened, so
    // a validation error cannot leave the archive open. Work on a local copy
    // so $this->manifestXml stays pristine. This means repeated saveToDisk() /
    // exportAsAttachedFile() calls on the same instance do not accumulate
    // duplicate manifest entries. array_unique() drops the duplicates that
    // segments can add.
    $manifestXml = $this->manifestXml;
    $imageNames = array_unique($this->manifestVars);
    if ($imageNames !== []) {
      // Use the namespace prefix of the template's manifest ("manifest:" in
      // the files that LibreOffice writes).
      if (!preg_match('#</([A-Za-z_][\w.-]*:)?manifest>\s*$#', $manifestXml, $close, PREG_OFFSET_CAPTURE)) {
        throw new OdfException('Cannot declare the images: META-INF/manifest.xml has no closing manifest tag');
      }
      $prefix = $close[1][0] ?? '';
      // Without a prefix the manifest uses a default namespace, which does not
      // apply to attributes: declare a prefix on each entry.
      $namespace = $prefix === '' ? ' xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0"' : '';
      $prefix = $prefix === '' ? 'manifest:' : $prefix;
      $manifdata = '';
      foreach ($imageNames as $val) {
        if (!isset($this->imageTypes[$val])) {
          throw new OdfException("Cannot declare the image '$val': its MIME type is unknown");
        }
        $manifdata .= '<' . $prefix . 'file-entry' . $namespace . ' ' . $prefix . 'media-type="' . htmlspecialchars($this->imageTypes[$val], ENT_QUOTES | ENT_XML1, 'UTF-8') . '" ' . $prefix . 'full-path="Pictures/' . htmlspecialchars($val, ENT_QUOTES | ENT_XML1, 'UTF-8') . '"/>' . "\n";
      }
      $manifestXml = substr_replace($manifestXml, $manifdata, $close[0][1], 0);
    }

    if ($this->file->open($this->tmpfile) !== TRUE) {
      throw new OdfException("Could not open temporary file '{$this->tmpfile}' for writing");
    }
    try {
      $this->parse();
      if (!$this->file->addFromString('content.xml', $this->contentXml) || !$this->file->addFromString('styles.xml', $this->stylesXml)) {
        throw new OdfException('Error during file export addFromString');
      }
      if (!$this->file->addFromString('META-INF/manifest.xml', $manifestXml)) {
        throw new OdfException('Error during manifest file export');
      }
      foreach ($this->images as $imageKey => $imageValue) {
        if (!$this->file->addFile($imageKey, 'Pictures/' . $imageValue)) {
          throw new OdfException("Error during image export: '$imageKey'");
        }
      }
      if ($this->metaDirty) {
        if (!$this->file->addFromString('meta.xml', $this->metaXml)) {
          throw new OdfException('Error during meta.xml export');
        }
      }
    }
    finally {
      // Always close, so PclZipProxy removes its temporary directory.
      // Seems to bug on windows CLI sometimes.
      $this->file->close();
    }
  }

  /**
   * Returns a variable of configuration.
   *
   * @param string $configKey
   *   The name of the configuration variable to retrieve.
   *
   * @return mixed
   *   The requested configuration value, or FALSE if the key does not exist.
   */
  public function getConfig(string $configKey): mixed {
    if (array_key_exists($configKey, $this->config)) {
      return $this->config[$configKey];
    }
    return FALSE;
  }

  /**
   * Get the current configuration.
   *
   * @return array<string, mixed>
   *   The complete configuration array.
   */
  public function getAllConfig(): array {
    return $this->config;
  }

  /**
   * Returns the temporary working file.
   *
   * @return string
   *   The path to the temporary working file.
   */
  public function getTmpfile(): string {
    return $this->tmpfile;
  }

  /**
   * Get the pixel to centimeter conversion ratio.
   *
   * @return float
   *   The pixel to centimeter conversion ratio.
   */
  public function getPixelToCm(): float {
    return self::PIXEL_TO_CM;
  }

  /**
   * Check that a file is a readable image and return its size.
   *
   * @internal Used by the image setters of Odf and Segment.
   *
   * @param string $path
   *   Path to the image.
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   When the file is missing, not readable or not a valid image.
   *
   * @return array<int|string, mixed>
   *   The result of getimagesize().
   */
  public function getImageSizeOrFail(string $path): array {
    if (!file_exists($path) || !is_readable($path)) {
      throw new OdfException("Image not found or not readable: '$path'");
    }
    // The @ keeps the notice for an empty or damaged file away from host
    // error handlers; the FALSE result is reported as an OdfException below.
    $size = @getimagesize($path);
    if ($size === FALSE || empty($size[0]) || empty($size[1])) {
      throw new OdfException("Invalid image: '$path'");
    }
    return $size;
  }

  /**
   * Check an image file and give it a name in Pictures/.
   *
   * Each file gets one name. Two files with the same base name get different
   * names ("red.png", "red-2.png"), and a name never replaces a picture of
   * the template.
   *
   * @param string $path
   *   Path to the image.
   *
   * @throws \Odtphp\Exceptions\OdfException
   *   When the file is missing, not readable or not a valid image.
   *
   * @return array{0: string, 1: array<int|string, mixed>}
   *   The name of the image in Pictures/ and the result of getimagesize().
   *
   * @internal Used by the image setters of Odf and Segment.
   */
  public function registerImage(string $path): array {
    $size = $this->getImageSizeOrFail($path);
    $realpath = (string) realpath($path);
    if (!isset($this->imageNames[$realpath])) {
      $basename = basename($path);
      $filename = pathinfo($basename, PATHINFO_FILENAME);
      $extension = pathinfo($basename, PATHINFO_EXTENSION);
      $suffix = $extension === '' ? '' : '.' . $extension;
      $name = $basename;
      for ($i = 2; in_array($name, $this->imageNames, TRUE) || str_contains($this->manifestXml, 'full-path="Pictures/' . htmlspecialchars($name, ENT_QUOTES | ENT_XML1, 'UTF-8') . '"'); $i++) {
        $name = $filename . '-' . $i . $suffix;
      }
      $this->imageNames[$realpath] = $name;
      $this->imageTypes[$name] = $size['mime'];
    }
    return [$this->imageNames[$realpath], $size];
  }

  /**
   * Recursive htmlspecialchars.
   *
   * @param mixed $value
   *   The value to convert.
   *
   * @return mixed
   *   The converted value.
   */
  protected function recursiveHtmlspecialchars($value): mixed {
    if (is_array($value)) {
      return array_map([$this, 'recursiveHtmlspecialchars'], $value);
    }
    else {
      return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8');
    }
  }

  /**
   * Update a custom property in the ODT file's meta.xml.
   *
   * The property must already exist in the document. To add new custom
   * properties, use the LibreOffice GUI (File > Properties > Custom Properties).
   *
   * @param mixed $key
   *   Name of the custom property to update. Must be a string.
   * @param mixed $value
   *   New value for the property. Must be a string.
   * @param bool $encode
   *   Whether to encode special XML characters for safe XML output.
   * @param string $charset
   *   Character set encoding of the input value (defaults to UTF-8).
   */
  public function updateCustomProperty(mixed $key, mixed $value, bool $encode = TRUE, string $charset = 'UTF-8'): self {
    if (!is_string($key) || !is_string($value)) {
      throw new OdfException('Key and value must be strings');
    }

    // Convert to UTF-8 before any encoding.
    if ($charset !== 'UTF-8') {
      $value = mb_convert_encoding($value, 'UTF-8', $charset);
      if ($value === FALSE) {
        throw new OdfException("Could not convert the value of $key from $charset to UTF-8");
      }
    }

    if ($this->metaXml === '') {
      throw new OdfException("Custom property '$key' not found: the document has no meta.xml");
    }
    $dom = new \DOMDocument();
    $prevErrors = libxml_use_internal_errors(TRUE);
    $loaded = $dom->loadXML($this->metaXml);
    libxml_use_internal_errors($prevErrors);
    if (!$loaded) {
      throw new OdfException('Failed to parse meta.xml as XML');
    }

    $xpath = new \DOMXPath($dom);
    $xpath->registerNamespace('meta', 'urn:oasis:names:tc:opendocument:xmlns:meta:1.0');

    // Iterate all meta:user-defined nodes to avoid XPath string-literal
    // escaping issues and attribute-ordering assumptions.
    $found = NULL;
    $nodes = $xpath->query('//meta:user-defined');
    if ($nodes !== FALSE) {
      foreach ($nodes as $node) {
        /** @var \DOMElement $node */
        if ($node->getAttributeNS('urn:oasis:names:tc:opendocument:xmlns:meta:1.0', 'name') === $key) {
          $found = $node;
          break;
        }
      }
    }
    if ($found === NULL) {
      throw new OdfException("Custom property '$key' not found in meta.xml");
    }

    // Remove existing content before setting the new value.
    while ($found->firstChild) {
      $found->removeChild($found->firstChild);
    }
    // Determine the final string to embed in the XML.
    // htmlspecialchars() with ENT_QUOTES encodes <, >, &, ", ' — DOM's
    // createTextNode() only encodes <, >, & and misses quotes.
    // For encode=FALSE the caller wants the value inserted verbatim.
    $finalValue = $encode
      ? htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8')
      : $value;

    // Use a unique placeholder text node so we can inject $finalValue
    // directly into the serialized XML without DOM re-encoding it.
    $placeholder = '___META_PH_' . md5(uniqid('', TRUE)) . '___';
    $found->appendChild($dom->createTextNode($placeholder));
    $this->metaXml = str_replace($placeholder, $finalValue, (string) $dom->saveXML());
    // Defer the actual ZIP write to saveInternal(), consistent with all other setters.
    $this->metaDirty = TRUE;
    return $this;
  }

  /**
   * Set a custom property in the ODT file's meta.xml.
   *
   * @deprecated Use updateCustomProperty() instead. This method will be
   *   removed in a future version.
   *
   * @param string $key
   *   Name of the custom property to update.
   * @param string $value
   *   New value for the property.
   * @param bool $encode
   *   Whether to encode special XML characters for safe XML output.
   * @param string $charset
   *   Character set encoding of the input value (defaults to UTF-8).
   */
  public function setCustomProperty(mixed $key, mixed $value, bool $encode = TRUE, string $charset = 'UTF-8'): self {
    return $this->updateCustomProperty($key, $value, $encode, $charset);
  }

  /**
   * Get the ZIP file handler.
   *
   * @return \Odtphp\Zip\ZipInterface
   *   The ZIP file handler.
   */
  public function getFile(): ZipInterface {
    return $this->file;
  }

  /**
   * Get the meta XML content.
   *
   * @return string
   *   The meta XML content.
   */
  public function getMetaXml(): string {
    return $this->metaXml;
  }

  /**
   * Check if a custom property exists in the ODT file.
   *
   * @param string $key The name of the custom property to check
   * @return bool TRUE if the property exists, FALSE otherwise
   */
  public function customPropertyExists(string $key): bool {
    if ($this->metaXml === '') {
      return FALSE;
    }
    $dom = new \DOMDocument();
    $prevErrors = libxml_use_internal_errors(TRUE);
    $loaded = $dom->loadXML($this->metaXml);
    libxml_use_internal_errors($prevErrors);
    if (!$loaded) {
      return FALSE;
    }
    $xpath = new \DOMXPath($dom);
    $xpath->registerNamespace('meta', 'urn:oasis:names:tc:opendocument:xmlns:meta:1.0');
    $nodes = $xpath->query('//meta:user-defined');
    if ($nodes === FALSE) {
      return FALSE;
    }
    foreach ($nodes as $node) {
      /** @var \DOMElement $node */
      if ($node->getAttributeNS('urn:oasis:names:tc:opendocument:xmlns:meta:1.0', 'name') === $key) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
