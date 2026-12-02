<?php

namespace LBWP\Theme\Component;

use CXml\Models\CXml;
use CXml\Models\Header;
use CXml\Models\Messages\ItemIn;
use CXml\Models\Messages\PunchOutOrderMessage;
use CXml\Models\Messages\PunchOutOrderMessageHeader;
use CXml\Models\Responses\PunchOutSetupResponse;
use CXml\Models\Responses\Status;
use Exception;
use LBWP\Module\General\Cms\SystemLog;
use LBWP\Theme\Base\Component as BaseComponent;
use SimpleXMLElement;
use WC_Order;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Component for default PunchOut cXML (setup request, cart return and order request).
 * Every incoming request must carry a sender identity and shared secret configured in LBWP_PUNCHOUT_CREDENTIALS:
 * [identity => ['secret' => string, 'postUrlHosts' => string[], 'customerId' => int (optional, else filter)]]
 * @package LBWP\Theme\Component
 * @author Mirko Baffa <mirko@comotive.ch>
 */
class CXMLPunchOut extends BaseComponent
{
  const string CACHE_GROUP = 'punchout_security_hash';
  const int START_TOKEN_TTL = 900;
  const int ORDER_LOCK_TTL = 300;
  const int MAX_BODY_BYTES = 1048576;
  const int MAX_QUANTITY = 10000;
  const string ORDER_REFERENCE_META = '_punchout_order_reference';
  const string REST_NAMESPACE = 'cxml/v1';

  /**
   * @var array|null the credential verified by the permission callback of the current order request
   */
  protected ?array $orderCredential = null;

  /**
   * @return void
   */
  public function setup(): void
  {
  }

  /**
   * Registers the punchout entry points
   * @return void
   */
  public function init(): void
  {
    if (isset($_GET['lbwp-cxml-punchout'])) {
      $this->sendPunchOutResponse();
    }

    if (is_string($_GET['punchout_start'] ?? null)) {
      $this->startPunchOutSession($_GET['punchout_start']);
    }

    if (isset($_SESSION['punchout_data'])) {
      add_action('woocommerce_after_cart_totals', [$this, 'renderPunchOutCart']);
    }

    add_action('rest_api_init', [$this, 'registerApiRoutes']);
    add_filter('rest_pre_serve_request', [$this, 'serveRawXml'], 10, 4);
  }

  /**
   * Register API route for PunchOut to create WooCommerce order
   * @return void
   */
  public function registerApiRoutes(): void
  {
    register_rest_route(self::REST_NAMESPACE, '/create-order', [
      'methods' => 'POST',
      'callback' => [$this, 'createWoocommerceOrder'],
      'permission_callback' => [$this, 'isAuthorizedOrderRequest'],
    ]);
  }

  /**
   * Answers a PunchOutSetupRequest with a single use start page URL, only for configured credentials
   * @return void
   */
  public function sendPunchOutResponse(): void
  {
    $this->loadLibrary();
    $body = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1) : '';
    SystemLog::mDebug('PunchOut Received', $this->maskSecrets($body));

    $xml = $this->parseXml($body);
    if ($xml === null) {
      $this->sendCxml(400, 'Bad Request');
    }

    $credential = $this->getVerifiedCredential($xml);
    if ($credential === null) {
      SystemLog::add('CXMLPunchOut', 'security', 'PunchOut setup rejected: invalid credential', ['ip' => $_SERVER['REMOTE_ADDR'] ?? '']);
      $this->sendCxml(401, 'Unauthorized');
    }

    $buyerCookie = $this->getXmlValue($xml, 'Request/PunchOutSetupRequest/BuyerCookie');
    $postUrl = $this->getXmlValue($xml, 'Request/PunchOutSetupRequest/BrowserFormPost/URL');
    if ($buyerCookie === '' || !$this->isAllowedPostUrl($postUrl, $credential)) {
      SystemLog::add('CXMLPunchOut', 'security', 'PunchOut setup rejected: invalid buyer cookie or post url', ['postUrl' => $postUrl]);
      $this->sendCxml(400, 'Bad Request');
    }

    $startPageUrl = $this->createStartPageUrl([
      'identity' => $credential['identity'],
      'customerId' => $credential['customerId'],
      'buyerCookie' => $buyerCookie,
      'postUrl' => $postUrl,
      'fromIdentity' => $this->getXmlValue($xml, 'Header/From/Credential/Identity'),
    ]);

    $response = new PunchOutSetupResponse();
    $response->setStartPageUrl($startPageUrl);
    $this->sendCxml(200, 'OK', $response);
  }

  /**
   * Render PunchOut form in cart to proceed to checkout (in punchout)
   * @return void
   */
  public function renderPunchOutCart(): void
  {
    $this->loadLibrary();
    $userData = $_SESSION['punchout_data'];

    $cXml = new CXml();
    $cXml->setPayloadId(time() . '@' . get_bloginfo('url'));
    $cXml->setHeader(new Header());

    $message = (new PunchOutOrderMessage())
      ->setBuyerCookie($userData['buyerCookie'])
      ->setCurrency(get_woocommerce_currency())
      ->setLocale(get_locale());
    $cXml->addMessage($message);

    $cart = WC()->cart;

    $header = (new PunchOutOrderMessageHeader())
      ->setTotalAmount(floatval($cart->get_total('edit')))
      ->setShippingCost($cart->get_shipping_total())
      ->setShippingDescription('Shipping cost')
      ->setTaxSum($cart->get_total_tax())
      ->setTaxDescription('Tax value');
    $message->setHeader($header);

    foreach ($cart->get_cart() as $cartItem) {
      $product = $cartItem['data'];
      $unspscNum = apply_filters('lbwp_punchout_default_unspsc', $product->get_meta('unspsc'), $product);

      // UnitOfMeasure must be one of the UN/CEFACT codes, EA = each
      $item = (new ItemIn())
        ->setQuantity(intval($cartItem['quantity']))
        ->setSupplierPartId($product->get_sku())
        ->setUnitPrice($product->get_price())
        ->setDescription($product->get_name())
        ->setUnitOfMeasure('EA')
        ->setClassificationDomain('UNSPSC')
        ->setClassification($unspscNum);

      $manufacturer = $product->get_meta('gtin');
      if ($manufacturer === '' || $manufacturer === null) {
        $manufacturer = $product->get_meta('provider-sku');
      }
      if ($manufacturer !== '' && $manufacturer !== null) {
        $item->setManufacturerName($manufacturer);
      }

      $message->addItem($item);
    }

    if (apply_filters('lbwp_punchout_include_shipping_item', true, $cart) && $cart->get_shipping_total() > 0) {
      // 78161500 is the UNSPSC code for "Delivery services"
      $shippingItem = (new ItemIn())
        ->setQuantity(1)
        ->setSupplierPartId('SHIPPING')
        ->setUnitPrice($cart->get_shipping_total())
        ->setDescription('Shipping cost')
        ->setUnitOfMeasure('EA')
        ->setClassificationDomain('UNSPSC')
        ->setClassification('78161500');
      $message->addItem($shippingItem);
    }

    echo '
      <form method="post" action="' . esc_url($userData['postUrl'], ['https']) . '">
        <input type="hidden" name="cxml-urlencoded" value="' . esc_attr($cXml->render()) . '">
        <input class="checkout-button button alt wc-forward punchout-proceed-button" type="submit" value="' . esc_attr__('Weiter zur Kasse', 'lbwp') . '">
      </form>
      <script>
        let wcButton = document.querySelector(".wc-proceed-to-checkout");
        if (wcButton) {
          wcButton.remove();
        }
      </script>
      <style>.wc-proceed-to-checkout{display: none;}</style>
    ';
  }

  /**
   * Permission callback of the order route: the OrderRequest must carry a configured sender credential
   * @param WP_REST_Request $request the order request
   * @return bool true if the sender credential is valid
   */
  public function isAuthorizedOrderRequest(WP_REST_Request $request): bool
  {
    $this->orderCredential = null;
    $xml = $this->parseXml($request->get_body());
    $credential = $xml === null ? null : $this->getVerifiedCredential($xml);

    if ($credential === null) {
      SystemLog::add('CXMLPunchOut', 'security', 'PunchOut order rejected: invalid credential', [
        'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
        'body' => $this->maskSecrets(substr($request->get_body(), 0, 4096)),
      ]);
      return false;
    }

    $this->orderCredential = $credential;
    return true;
  }

  /**
   * Create WooCommerce order from a verified PunchOut OrderRequest
   * @param WP_REST_Request $request the order request
   * @return WP_REST_Response the cxml status response
   */
  public function createWoocommerceOrder(WP_REST_Request $request): WP_REST_Response
  {
    $this->loadLibrary();
    SystemLog::mDebug('PunchOut Order Received', $this->maskSecrets($request->get_body()));

    $xml = $this->parseXml($request->get_body());
    if ($xml === null || $this->orderCredential === null) {
      return $this->getCxmlResponse(401, 'Unauthorized');
    }

    $lines = $this->getOrderLines($xml);
    $reference = $this->getOrderReference($xml);
    if (empty($lines) || $reference === '') {
      SystemLog::mDebug('PunchOut Order Received: No valid items or reference', $this->maskSecrets($request->get_body()));
      return $this->getCxmlResponse(400, 'Bad Request');
    }

    if (!wp_cache_add(md5($reference), 1, self::CACHE_GROUP . '_lock', self::ORDER_LOCK_TTL) || $this->isKnownOrderReference($reference)) {
      SystemLog::add('CXMLPunchOut', 'security', 'PunchOut order rejected: duplicate reference', ['reference' => $reference]);
      return $this->getCxmlResponse(409, 'Conflict');
    }

    $order = $this->buildOrder($lines, $this->orderCredential['customerId'], $reference);
    do_action('lbwp_punchout_order_created', $order->get_id());

    return $this->getCxmlResponse(200, 'OK', new PunchOutSetupResponse());
  }

  /**
   * Outputs the cxml responses of our routes as raw xml instead of json
   * @param bool $served whether the request has already been served
   * @param WP_HTTP_Response $result the response
   * @param WP_REST_Request $request the request
   * @param WP_REST_Server $_server the rest server
   * @return bool true if we served the response
   */
  public function serveRawXml(bool $served, WP_HTTP_Response $result, WP_REST_Request $request, WP_REST_Server $_server): bool
  {
    if ($served || !str_starts_with($request->get_route(), '/' . self::REST_NAMESPACE . '/') || !is_string($result->get_data())) {
      return $served;
    }

    header('Content-Type: text/xml; charset=utf-8');
    echo $result->get_data();
    return true;
  }

  /**
   * Logs in the punchout customer once for a valid start token
   * @param string $token the start token from the start page url
   * @return void
   */
  protected function startPunchOutSession(string $token): void
  {
    if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
      return;
    }

    $data = wp_cache_get($token, self::CACHE_GROUP);
    wp_cache_delete($token, self::CACHE_GROUP);
    if (!is_array($data) || intval($data['customerId'] ?? 0) <= 0) {
      return;
    }

    $_SESSION['punchout_data'] = $data;
    SystemLog::mDebug('PunchOut Login', ['identity' => $data['identity'], 'customerId' => $data['customerId']]);
    wp_set_auth_cookie(intval($data['customerId']), false, true);

    $cart = WC()->cart;
    if (is_null($cart)) {
      wc_load_cart();
      $cart = WC()->cart;
    }
    $cart->empty_cart();
  }

  /**
   * Stores the punchout data under a random single use token
   * @param array $data identity, customer, buyer cookie and post url of the session
   * @return string the start page url
   */
  protected function createStartPageUrl(array $data): string
  {
    $token = bin2hex(random_bytes(32));
    wp_cache_set($token, $data, self::CACHE_GROUP, self::START_TOKEN_TTL);
    return get_bloginfo('url') . '?punchout_start=' . $token;
  }

  /**
   * Returns the configured credential for the sender of the request, if its shared secret matches
   * @param SimpleXMLElement $xml the cxml request
   * @return array|null the credential incl. identity and customerId, null if invalid
   */
  protected function getVerifiedCredential(SimpleXMLElement $xml): ?array
  {
    $identity = $this->getXmlValue($xml, 'Header/Sender/Credential/Identity');
    $secret = $this->getXmlValue($xml, 'Header/Sender/Credential/SharedSecret');
    $credentials = defined('LBWP_PUNCHOUT_CREDENTIALS') && is_array(LBWP_PUNCHOUT_CREDENTIALS) ? LBWP_PUNCHOUT_CREDENTIALS : [];
    $credential = $credentials[$identity] ?? null;

    if ($identity === '' || $secret === '' || !is_array($credential) || !is_string($credential['secret'] ?? null) || $credential['secret'] === '') {
      return null;
    }
    if (!hash_equals($credential['secret'], $secret)) {
      return null;
    }

    $customerId = intval($credential['customerId'] ?? apply_filters('lbwp_punchout_customer_id', 0, $identity));
    if ($customerId <= 0) {
      return null;
    }

    return ['identity' => $identity, 'customerId' => $customerId, 'postUrlHosts' => (array) ($credential['postUrlHosts'] ?? [])];
  }

  /**
   * Only https urls on the hosts configured for the credential may receive the cart
   * @param string $url the BrowserFormPost url
   * @param array $credential the verified credential
   * @return bool true if allowed
   */
  protected function isAllowedPostUrl(string $url, array $credential): bool
  {
    if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false || preg_match('/["\'<>\s]/', $url) === 1) {
      return false;
    }

    $parts = parse_url($url);
    if (strtolower($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])) {
      return false;
    }

    $hosts = array_map('strtolower', $credential['postUrlHosts']);
    return in_array(strtolower($parts['host'] ?? ''), $hosts, true);
  }

  /**
   * Collects the valid order lines, rejecting the whole order on invalid quantities of known products
   * @param SimpleXMLElement $xml the OrderRequest
   * @return array list of [product, quantity], empty if invalid
   */
  protected function getOrderLines(SimpleXMLElement $xml): array
  {
    $lines = [];
    foreach ($this->getXmlNodes($xml, 'Request/OrderRequest/ItemOut') as $item) {
      $productId = $this->getProductIdBySku($this->getXmlValue($item, 'ItemID/SupplierPartID'));
      if ($productId === 0) {
        continue;
      }

      $quantity = (int) ($item['quantity'] ?? 0);
      if ($quantity < 1 || $quantity > self::MAX_QUANTITY) {
        return [];
      }

      $lines[] = [wc_get_product($productId), $quantity];
    }

    return $lines;
  }

  /**
   * Finds the product by the exact SKU, then by its integer form (buyers may add leading zeros or spaces)
   * @param string $sku the SupplierPartID
   * @return int the product id or 0, also for non-product lines like SHIPPING
   */
  protected function getProductIdBySku(string $sku): int
  {
    if ($sku === '') {
      return 0;
    }

    $productId = intval(wc_get_product_id_by_sku($sku));
    if ($productId === 0 && intval($sku) > 0) {
      $productId = intval(wc_get_product_id_by_sku((string) intval($sku)));
    }

    return $productId;
  }

  /**
   * @param SimpleXMLElement $xml the OrderRequest
   * @return string the buyer order id, falling back to the payload id
   */
  protected function getOrderReference(SimpleXMLElement $xml): string
  {
    $orderId = $this->getXmlNodes($xml, 'Request/OrderRequest/OrderRequestHeader')[0]['orderID'] ?? '';
    $reference = trim((string) $orderId);
    if ($reference === '') {
      $reference = trim((string) ($xml['payloadID'] ?? ''));
    }

    return substr($reference, 0, 191);
  }

  /**
   * @param string $reference the buyer order reference
   * @return bool true if an order with this reference already exists
   */
  protected function isKnownOrderReference(string $reference): bool
  {
    $orders = wc_get_orders([
      'limit' => 1,
      'return' => 'ids',
      'status' => array_keys(wc_get_order_statuses()),
      'meta_key' => self::ORDER_REFERENCE_META,
      'meta_value' => $reference,
    ]);

    return !empty($orders);
  }

  /**
   * Creates and saves the order for the punchout customer
   * @param array $lines list of [product, quantity]
   * @param int $customerId the punchout customer
   * @param string $reference the buyer order reference
   * @return WC_Order the saved order
   */
  protected function buildOrder(array $lines, int $customerId, string $reference): WC_Order
  {
    $order = wc_create_order();
    foreach ($lines as [$product, $quantity]) {
      $order->add_product($product, $quantity);
    }

    $order->set_customer_id($customerId);
    $order->set_status('processing');
    $order->update_meta_data(self::ORDER_REFERENCE_META, $reference);

    $shippingItem = apply_filters('lbwp_punchout_shipping_cost', null, $order);
    if ($shippingItem !== null) {
      $order->add_item($shippingItem);
    }

    $order->set_address([
      'first_name' => get_user_meta($customerId, 'billing_first_name', true),
      'last_name' => get_user_meta($customerId, 'billing_last_name', true),
      'company' => get_user_meta($customerId, 'billing_company', true),
      'city' => get_user_meta($customerId, 'billing_city', true),
      'postcode' => get_user_meta($customerId, 'billing_postcode', true),
    ], 'billing');

    $order->calculate_totals();
    $order->save();
    return $order;
  }

  /**
   * Parses untrusted xml without network access, returns null instead of throwing
   * @param string $body the raw request body
   * @return SimpleXMLElement|null the document or null if invalid or too large
   */
  protected function parseXml(string $body): ?SimpleXMLElement
  {
    if ($body === '' || strlen($body) > self::MAX_BODY_BYTES) {
      return null;
    }

    $previous = libxml_use_internal_errors(true);
    try {
      $xml = new SimpleXMLElement($body, LIBXML_NONET);
    } catch (Exception) {
      $xml = null;
    }
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    return $xml;
  }

  /**
   * Returns the nodes of a path, also accepting an all lowercase document
   * @param SimpleXMLElement $xml the context node
   * @param string $path the xpath in cxml casing
   * @return SimpleXMLElement[] the matching nodes
   */
  protected function getXmlNodes(SimpleXMLElement $xml, string $path): array
  {
    $nodes = $xml->xpath($path);
    if (empty($nodes)) {
      $nodes = $xml->xpath(strtolower($path));
    }

    return is_array($nodes) ? $nodes : [];
  }

  /**
   * @param SimpleXMLElement $xml the context node
   * @param string $path the xpath in cxml casing
   * @return string the trimmed text of the first matching node or an empty string
   */
  protected function getXmlValue(SimpleXMLElement $xml, string $path): string
  {
    $nodes = $this->getXmlNodes($xml, $path);
    return isset($nodes[0]) ? trim((string) $nodes[0]) : '';
  }

  /**
   * @param string $body raw cxml
   * @return string the cxml with masked shared secrets, safe for logging
   */
  protected function maskSecrets(string $body): string
  {
    return preg_replace('#(<SharedSecret[^>]*>).*?(</SharedSecret>)#is', '$1***$2', $body) ?? '';
  }

  /**
   * @param int $code the cxml status code
   * @param string $text the status text
   * @param PunchOutSetupResponse|null $response an optional additional response
   * @return string the rendered cxml document
   */
  protected function renderCxml(int $code, string $text, ?PunchOutSetupResponse $response = null): string
  {
    $cXml = new CXml();
    $cXml->setPayloadId(time() . '@' . get_bloginfo('url'));
    $cXml->addResponse(new Status($code, $text));
    if ($response !== null) {
      $cXml->addResponse($response);
    }

    return $cXml->render();
  }

  /**
   * @param int $code the cxml and http status code
   * @param string $text the status text
   * @param PunchOutSetupResponse|null $response an optional additional response
   * @return WP_REST_Response the response, served raw by serveRawXml
   */
  protected function getCxmlResponse(int $code, string $text, ?PunchOutSetupResponse $response = null): WP_REST_Response
  {
    return new WP_REST_Response($this->renderCxml($code, $text, $response), $code);
  }

  /**
   * Sends a cxml response outside of the rest api and ends the request
   * @param int $code the cxml and http status code
   * @param string $text the status text
   * @param PunchOutSetupResponse|null $response an optional additional response
   * @return never
   */
  protected function sendCxml(int $code, string $text, ?PunchOutSetupResponse $response = null): never
  {
    status_header($code);
    header('Content-Type: text/xml; charset=utf-8');
    echo $this->renderCxml($code, $text, $response);
    exit;
  }

  /**
   * @return void
   */
  protected function loadLibrary(): void
  {
    require_once ABSPATH . 'wp-content/plugins/lbwp/resources/libraries/cxml/vendor/autoload.php';
  }
}
