<?php

namespace LBWP\Aboon\Erp\SapByd;

use LBWP\Aboon\Erp\Entity\Order as ImportOrder;
use LBWP\Aboon\Erp\Order as OrderBase;

/**
 * ERP implementation for SapByd
 * @package LBWP\Aboon\Erp\Sage
 */
abstract class Order extends OrderBase
{
  /**
   * @var string
   */
  public static $sapHostName = 'myXXXXXX.sap.com';
  /**
   * @var string
   */
  public static $sapUserName = '_WOOCOMMERCE';
  /**
   * @var string
   */
  public static $sapPassword = '**********';

  /** TODO
   * @param int $page the page to load
   * @return array a list of order ids on that page
   */
  protected function getPagedOrderIds(int $page): array
  {
    return array();
  }

  /** TODO
   * @param mixed $remoteId remote id given from external system
   * @return mixed the validated remote od
   */
  protected function validateRemoteId($remoteId)
  {
    return $remoteId;
  }

  /** TODO
   * @param mixed $remoteId the id of the order in the remote system
   * @return ImportOrder predefined order object that can be imported or updated
   */
  protected function convertOrder($remoteId): ImportOrder
  {
    // Not implemented yet: returns an empty order, the SAP ByD order trigger payload
    // (webhook JSON) is not evaluated, do not read request data into this stub
    return new ImportOrder('', '');
  }
}