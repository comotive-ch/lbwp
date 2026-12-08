<?php

namespace LBWP\Module\Forms\Item;

use LBWP\Util\Strings;

/**
 * This will display a calculation
 * @package LBWP\Module\Forms\Item
 * @author Michael Sebel <michael@comotive.ch>
 */
class Calculation extends Base
{
  /**
   * @var int internal counter to use this field multiple times
   */
  protected static $internalCounter = 0;
  /**
   * @var int number of calculations rendered per field, one is picked randomly by the js
   */
  const CALC_SET_SIZE = 100;
  /**
   * @var array set the field config for this field
   */
  protected $fieldConfig = array(
    'name' => 'Spamschutz (Rechnung)',
    'help' => 'Rechnung um Spam zu verhindern',
    'group' => 'Spezial-Felder'
  );

  /**
   * Extend the parameter configuration for the editor
   */
  protected function setParamConfig()
  {

  }

  /**
   * @param string $key the key of the item
   */
  public function load($key)
  {
    // Set the id
    $this->params['id'] = $key . '_' . $this->formHandler->getNextId();
    $this->params['key'] = $key;
    $this->params['pflichtfeld'] = 'ja';
    $this->params['description'] = 'Rechnung - Schutz vor Spam';
    $this->params['feldname'] = 'Spamschutz';
  }

  /**
   * Verify the submitted answer against the calculation set identified by the set id.
   * The set is derived deterministically from the set id, the expected answer hashes
   * never reach the page source and nothing has to be stored server side.
   * @param string $value the answer typed by the user
   * @param string $challenge the "<setId>|<token>" pair set by the calculation script
   * @return bool true if the answer matches the shown calculation
   */
  protected function isAnswerCorrect($value, $challenge)
  {
    list($setId, $token) = array_pad(explode('|', $challenge, 2), 2, '');
    if (!preg_match('/^[a-zA-Z0-9]{32}$/', $setId) || !preg_match('/^[a-f0-9]{32}$/', $token)) {
      return false;
    }

    // Find out which calculation of the set was shown, the whole set is derived from the id
    for ($i = 0; $i < self::CALC_SET_SIZE; $i++) {
      if (!hash_equals($this->getCalculationToken($setId, $i), $token)) {
        continue;
      }

      list(, $hash) = $this->getCalculation($setId, $i);
      return hash_equals($hash, md5($value . LOGGED_IN_KEY));
    }

    return false;
  }

  /**
   * @param array $args the shortcode params
   * @param string $content the shortcode content
   * @return string HTML code to display
   */
  public function getElement($args, $content)
  {
    $this->addFormFieldConditions($args['conditions']);
    $attr = $this->getDefaultAttributes($args);
    $internalId = (++self::$internalCounter);

    // Make the field (hidden field has a distraction name)
    $field =
      '<span class="lbwp-form-calc-label">' .
      __('Type in the result of the following calculation:', 'lbwp') . '</span> <span class="lbwpFormCalc" id="lfci_' . $internalId . '"></span>
      <input type="text" value=""' . $attr . '/>
      <input type="hidden" value="" id="lfll_' . $internalId . '" name="lbwpFormLiegeLever" />
    ';

    // Display a send button
    $html = Base::$template;
    $html = str_replace('{id}', $this->get('id'), $html);
    $html = str_replace('{label}', $this->params['feldname'], $html);
    $html = str_replace('{class}', trim('number-field ' . $this->params['class']), $html);
    $html = str_replace('{field}', $field, $html);

    // Add the various possible calculations that are selected randomly
    $html .= $this->addCalculatorScript($internalId);

    return $html;
  }

  /**
   * @param array $args the shortcode params
   * @return string the user value, if the form has been sent
   */
  public function getValue($args = array())
  {
    // Get the value from post, if set
    if (isset($_POST[$this->get('id')])) {
      $value = $_POST[$this->get('id')];
      // If the form is being executed, check if the calculation is correct
      if ($this->formHandler->executingForm) {
        if (!$this->isAnswerCorrect($value, (string) ($_POST['lbwpFormLiegeLever'] ?? ''))) {
          $this->formHandler->fieldError = true;
        }
      }

      return $value;
    }

    // No value means error
    $this->formHandler->fieldError = true;
    return false;
  }

  /**
   * This adds a few possible random calculations and it will select one of
   * them randomly as the result that must be given to the backend.
   * @param int $id internal id to make this work with multiple uses
   * @return string
   */
  protected function addCalculatorScript($id)
  {
    // The calculations are derived from the set id, only the display strings reach
    // the page source, the answer hashes stay on the server
    $setId = Strings::getRandom(32);
    $calculations = array();
    for ($i = 0; $i < self::CALC_SET_SIZE; $i++) {
      list($token, $hash, $display) = $this->getCalculation($setId, $i);
      $calculations[$token] = $display;
    }

    // The script code
    return '
      <script type="text/javascript">
        jQuery(function() {
          var calcSet = "' . esc_js($setId) . '";
          var calcObject = ' . json_encode($calculations, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) . ';
          var calcKeys = ' . json_encode(array_keys($calculations), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) . ';
          var randomIndex = Math.floor(Math.random() * (calcKeys.length-1 - 0)) + 0;
          var calcRandomKey = calcKeys[randomIndex];
          jQuery("#lfll_' . $id . '").val(calcSet + "|" + calcRandomKey);
          jQuery("#lfci_' . $id . '").html(calcObject[calcRandomKey]);
        });
      </script>
    ';
  }

  /**
   * The opaque token of one calculation of a set, derived from the set id
   * @param string $setId the id of the rendered set
   * @param int $index the index within the set
   * @return string the 32 char token
   */
  protected function getCalculationToken($setId, $index)
  {
    return md5($setId . '|' . $index . '|token');
  }

  /**
   * Build one deterministic calculation of a set, so the server can recompute the
   * whole set from the set id alone during verification
   * @param string $setId the id of the rendered set
   * @param int $index the index within the set
   * @return array 0=opaque token 1=expected answer hash 2=calculation for display
   */
  protected function getCalculation($setId, $index)
  {
    // Derive the numbers from the set id, mt_rand must not be used for the spam check
    $seed = md5($setId . '|' . $index);
    $first = 5 + (hexdec(substr($seed, 0, 4)) % 6);
    $second = 1 + (hexdec(substr($seed, 4, 4)) % 5);
    $operatorIndex = hexdec(substr($seed, 8, 4)) % 3;
    switch ($operatorIndex) {
      case 0:
        $operator = '-';
        $result = $first - $second;
        break;
      case 1:
        $operator = 'x';
        $result = $first * $second;
        break;
      case 2:
      default:
        $operator = '+';
        $result = $first + $second;
        break;
    }

    return array(
      $this->getCalculationToken($setId, $index),
      md5($result . LOGGED_IN_KEY),
      $first . '&nbsp;' . $operator . '&nbsp;' . $second
    );
  }
} 