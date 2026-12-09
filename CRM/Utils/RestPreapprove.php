<?php
/**
 * Wrapper for Rest class permitting ajax api without the access AJAX API
 * for the specific action 'preapprove'.
 *
 * See https://github.com/eileenmcnaughton/nz.co.fuzion.omnipaymultiprocessor/issues/108
 */
class CRM_Utils_RestPreapprove extends CRM_Utils_REST {

  /**
   * Run ajax request.
   *
   * @return array
   */
  public static function ajax() {
    // Read the values the same way CRM_Utils_REST::ajax() does so we check
    // what will actually be dispatched. fnName takes precedence over
    // entity/action in the parent so it is not permitted for preapprove.
    $requestParams = CRM_Utils_Request::exportValues();
    $action = strtolower((string) ($requestParams['action'] ?? ''));
    $entity = str_replace('_', '', strtolower((string) ($requestParams['entity'] ?? '')));
    $isPreapprove = $action === 'preapprove' && $entity === 'paymentprocessor' && !isset($requestParams['fnName']);
    if (!$isPreapprove && !CRM_Core_Permission::check([['access CiviCRM', 'access AJAX API']])) {
      CRM_Utils_System::permissionDenied();
      return NULL;
    }
    return CRM_Utils_REST::ajax();
  }

}
