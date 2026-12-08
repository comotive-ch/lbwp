<?php

namespace LBWP\Theme\Feature;

use LBWP\Module\Frontend\HTMLCache;
use LBWP\Util\ArrayManipulation;
use LBWP\Util\File;
use LBWP\Util\Strings;
use LBWP\Core as LbwpCore;
use LBWP\Module\Backend\S3Upload;
use WP_Post;

/**
 * Allow to make multi column layouts with specified break html tags
 * Defaults to use a <hr> Tag for spanning
 * @author Michael Sebel <michael@comotive.ch>
 * @package LBWP\Theme\Feature
 */
class PrintToPdf
{
  /**
   * @var array Contains all options for the breadcrumb
   */
  protected $options = array(
    'apiKey' => 'H3CM2Yff0XwryukWJdB',
    'libraryVersion' => '1.3.0',
    'devDomainReplace' => '',
    'transferHtml' => false,
    'useAttachments' => true,
    'useJavascript' => true,
    'urlParameters' => array(),
    'userAgentBlacklist' => array(
      '*googlebot*',
      '*crawler*',
      '*bingbot*',
      '*duckduckgo*',
      '*meta*search*',
      '*slurp*'
    )
  );
  /**
   * @var PrinttoPdf the instance
   */
  protected static $instance = NULL;
  /**
   * @var string the meta param for the presaved pdf
   */
  const META_PDF_URL = 'print-to-pdf-url';
  /**
   * @var string the meta param for the attachment id
   */
  const META_PDF_ATTACHMENT_ID = 'print-to-pdf-attachment-id';

  /**
   * Can only be called within init
   */
  protected function __construct($options)
  {
    $this->options = ArrayManipulation::deepMerge($this->options, $options);
    // Prefer the key from wp-config (DOCRAPTOR_API_KEY), the hardcoded one is a legacy fallback
    // TODO: Rotate this key in the DocRaptor account and remove the fallback once DOCRAPTOR_API_KEY is set everywhere.
    if (defined('DOCRAPTOR_API_KEY') && strlen(DOCRAPTOR_API_KEY) > 0) {
      $this->options['apiKey'] = DOCRAPTOR_API_KEY;
    }
    $version = $this->options['libraryVersion'];

    // Include the doc raptor autoloader to gain access to the classes
    require_once ABSPATH . '/wp-content/plugins/lbwp/resources/libraries/docraptor/' . $version . '/autoload.php';

    // Add the filters to delete the pdf on save with published posts that have a pdf
    add_action('save_post', array($this, 'onSaveFlushPdfData'));
    add_action('wp', array($this, 'listenForPdfParam'));
  }

  /**
   * Listen for the pdf generation parameter. We need to to this on "wp" action, because
   * earlier, the permalinks of custom types might not be generated correctly
   */
  public function listenForPdfParam()
  {
    if (isset($_GET['print-to-pdf']) && intval($_GET['print-to-pdf']) > 0 && !$this->isBlacklisted() && !is_404()) {
      $postId = intval($_GET['print-to-pdf']);
      // Only published posts, or unpublished ones for users allowed to edit them
      $post = get_post($postId);
      if (!($post instanceof WP_Post)
        || ($post->post_status !== 'publish' && !current_user_can('edit_post', $postId))) {
        return;
      }

      $filename = isset($_GET['filename']) ? sanitize_title($_GET['filename']) : '';
      $this->generatePostPdf($postId, $filename);
    }
  }

  /**
   * DocRaptor crashes, if a bot calls the link without loading JS
   * @return bool true, if the agent is blacklisted for generation of pdfs
   */
  protected function isBlacklisted()
  {
    $status = false;
    $userAgent = strtolower(trim($_SERVER['HTTP_USER_AGENT']));
    foreach ($this->options['userAgentBlacklist'] as $entry) {
      if (fnmatch($entry, $userAgent)) {
        return true;
      }
    }

    return false;
  }

  /**
   * On save of an object, flush PDF data (delete actual attachment) and meta
   */
  public function onSaveFlushPdfData($postId)
  {
    $url = get_post_meta($postId, self::META_PDF_URL, true);
    $attachmentId = intval(get_post_meta($postId, self::META_PDF_ATTACHMENT_ID, true));
    // If either of both if valid, delete all for next generation
    if (Strings::isURL($url) || $attachmentId > 0) {
      delete_post_meta($postId, self::META_PDF_URL);
      delete_post_meta($postId, self::META_PDF_ATTACHMENT_ID);
      if ($attachmentId > 0) {
        wp_delete_attachment($attachmentId, true);
      }
      /** @var S3Upload $upload to the upload */
      $upload = LbwpCore::getModule('S3Upload');
      $upload->deleteFile($url);
    }
  }

  /**
   * Generates a pdf, saves it as attachment to the post and saves a meta param
   * @param int $postId the post we should generate a pdf of
   * @param string $filename optional filename override, defaults to the post's post_name
   */
  protected function generatePostPdf($postId, $filename = '')
  {
    $printedPost = get_post($postId);
    if (Strings::isEmpty($filename)) {
      $filename = $printedPost->post_name;
    }

    // Get the pdf data and save as temporary file (That will be dismissed by the server)
    $data = $this->getPdfDataStream($printedPost, $filename);
    $fileUrl = $this->uploadToCdn($data, $printedPost, $filename);
    // Save a meta field with the actual URL
    update_post_meta($printedPost->ID, self::META_PDF_URL, $fileUrl);

    // Create a local attachment if needed
    if ($this->options['useAttachments']) {
      // Save the PDF as an attachment to the post
      $attachment = array(
        'post_mime_type' => 'application/pdf',
        'post_title' => $filename . '.pdf',
        'post_name' => $filename . '-pdf',
        'post_content' => '',
        'post_status' => 'inherit',
        'post_parent' => $printedPost->ID,
        'guid' => $fileUrl
      );

      // Insert the attachment (Which automatically uploads to CDN)
      $attachmentId = wp_insert_attachment($attachment, false, $postId);
      update_post_meta($attachmentId, '_wp_attached_file', str_replace(LbwpCore::getCdnFileUri(), '', $fileUrl));
      update_post_meta($printedPost->ID, self::META_PDF_ATTACHMENT_ID, $attachmentId);
    }

    // Flush the cache for this page (to regenerate the page using the meta link)
    HTMLCache::cleanPostHtmlCache($printedPost->ID);

    // Directly output the file for the generating user
    header('Content-Type: application/pdf');
    header('Cache-Control: private, must-revalidate, post-check=0, pre-check=0, max-age=1');
    header('Pragma: public');
    header('Expires: Sat, 26 Jul 1997 05:00:00 GMT'); // Date in the past
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s') . ' GMT');
    header('Content-Disposition: inline; filename="' . $attachment['post_title'] . '"');
    echo $data;
    exit;
  }

  /**
   * @param string $data file stream
   * @param \WP_Post $printedPost
   * @param string $filename the filename to use, without extension
   * @return string the uploaded file url
   */
  protected function uploadToCdn($data, $printedPost, $filename)
  {
    // Save the file on hard disk first
    $filePath = File::getNewUploadFolder() . $filename . '.pdf';
    file_put_contents($filePath, $data);
    /** @var S3Upload $upload to the upload */
    $upload = LbwpCore::getModule('S3Upload');
    return $upload->uploadDiskFile($filePath);
  }

  /**
   * @param \WP_Post $printedPost
   * @param string $filename the filename to use, without extension
   * @return string the pdf data stream
   */
  protected function getPdfDataStream($printedPost, $filename)
  {
    // Get the PDF stream from doc raptor
    $config = \DocRaptor\Configuration::getDefaultConfiguration();
    $config->setUsername($this->options['apiKey']);
    $docraptor = new \DocRaptor\DocApi();
    $document = new \DocRaptor\Doc();

    // Configure the document
    $document->setTest(defined('LOCAL_DEVELOPMENT'));
    $document->setJavascript($this->options['useJavascript']);
    $document->setName($filename . '.pdf');
    $document->setIgnoreConsoleMessages(true);
    $document->setDocumentType('pdf');
    $document->setStrict('none');
    $document->setPipeline('10.1');

    // Set the document url
    $url = $this->parametrize(get_permalink($printedPost->ID));
    // Grab the html locally, when developing
    if (defined('LOCAL_DEVELOPMENT')) {
      $html = apply_filters('lbwp_pdf_print_filtered_html', file_get_contents($url));
      // Swap the local dev host for the live host (both without protocol)
      $html = str_replace(LBWP_HOST, $this->options['devDomainReplace'], $html);
      // The live site is always https, so force it everywhere
      $html = str_replace('http://' . $this->options['devDomainReplace'], 'https://' . $this->options['devDomainReplace'], $html);
      $html = str_replace('="//', '="https://', $html);
      $html = str_replace('="/', '="https://' . $this->options['devDomainReplace'] . '/', $html);
      $document->setDocumentContent($html);
    } else {
      // Decide between classic url transfer or internal html fetch and filter
      if ($this->options['transferHtml']) {
        $html = apply_filters('lbwp_pdf_print_filtered_html', file_get_contents($url));
        $document->setDocumentContent($html);
      } else {
        $document->setDocumentUrl($url);
      }
    }

    return $docraptor->createDoc($document);
  }

  /**
   * @param string $url the basic url
   * @return string the url parameters to be added
   */
  protected function parametrize($url)
  {
    if (count($this->options['urlParameters']) > 0) {
      foreach ($this->options['urlParameters'] as $key => $value) {
        $url = Strings::attachParam($key, $value, $url);
      }
    }

    return $url;
  }

  /**
   * @param array $options load the given options
   */
  public static function init($options = array())
  {
    self::$instance = new PrintToPdf($options);
  }

  /**
   * @param int $postId the post that needs to be made a PDF of
   * @param string $filename optional filename override, defaults to the post's post_name
   * @param array $params additional params
   * @return string url to generator or directly load the post PDF
   */
  public static function getSinglePdfLink($postId, $filename = '', $params = array())
  {
    $url = get_post_meta($postId, self::META_PDF_URL, true);
    if (!Strings::isURL($url)) {
      if (Strings::isEmpty($filename)) {
        $filename = get_post($postId)->post_name;
      }

      $url = get_permalink($postId);
      $url = Strings::attachParam('print-to-pdf', $postId, $url);
      $url = Strings::attachParam('filename', sanitize_title($filename), $url);
      foreach ($params as $key => $value) {
        $url = Strings::attachParam($key, $value, $url);
      }
    }

    return $url;
  }
}
