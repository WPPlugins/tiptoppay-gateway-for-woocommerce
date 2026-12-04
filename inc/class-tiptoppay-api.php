<?php
  
  if (!defined('ABSPATH')) exit; // Exit if accessed directly
  
  class TipTopPay_Api
  {
    private $enabledDMS;
    private $status_chancel;
    private $status_pay;
    private $api_pass;
    private $DMS_AU_status;
    private $public_id;
    
    public function __construct($enabledDMS, $statusChancel, $statusPay, $apiPass, $DMS_AU_status, $publicID)
    {
      $this->enabledDMS = $enabledDMS;
      $this->status_chancel = $statusChancel;
      $this->status_pay = $statusPay;
      $this->api_pass = $apiPass;
      $this->DMS_AU_status = $DMS_AU_status;
      $this->public_id = $publicID;
    }
    
    public function processRequest()
    {
      if (!$this->hasValidSignature()) {
        exit('{"error":"access denied"}');
      }

      if (empty($_POST)) {
        exit('{"error":"empty request"}');
      }

      $action = sanitize_text_field($_GET['action'] ?? '');
      $request = [
        'Data' => sanitize_text_field($_POST['Data'] ?? ''),
        'TransactionId' => sanitize_text_field($_POST['TransactionId'] ?? ''),
        'AccountId' => sanitize_text_field($_POST['AccountId'] ?? ''),
        'CardExpDate' => sanitize_text_field($_POST['CardExpDate'] ?? ''),
        'CardLastFour' => sanitize_text_field($_POST['CardLastFour'] ?? ''),
        'CardType' => sanitize_text_field($_POST['CardType'] ?? ''),
        'Token' => sanitize_text_field($_POST['Token'] ?? ''),
        'InvoiceId' => sanitize_text_field($_POST['InvoiceId'] ?? ''),
        'Type' => sanitize_text_field($_POST['Type'] ?? ''),
        'Url' => sanitize_text_field($_POST['Url'] ?? ''),
        'Amount' => $_POST['Amount'] ?? ''
      ];

      switch ($action) {
        case 'check':
          $this->processCheckAction($request);
          break;
        case 'fail':
          $this->processFailAction($request);
          break;
        case 'pay':
          $this->processSuccessAction($request);
          break;
        case 'confirm':
          $this->processConfirmAction($request);
          break;
        case 'receipt':
          $this->processReceiptAction($request);
          break;
        case 'cancel':
        case 'void':
        case 'refund':
          $this->processRefundAction($request);
          break;
        default:
          exit('{"error":"unknown action"}');
      }
      
      die();
    }

    private function hasValidSignature()
    {
      $signature = $_SERVER['HTTP_CONTENT_HMAC'] ?? '';
      if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($signature) || $signature === '' || !is_string($this->api_pass) || $this->api_pass === '') {
        return false;
      }

      $body = file_get_contents('php://input');
      if ($body === false || $body === '') {
        return false;
      }

      $expected = base64_encode(hash_hmac('sha256', $body, $this->api_pass, true));

      return hash_equals($expected, $signature);
    }
    
    public function processCheckAction($request)
    {
      if (($request['InvoiceId'] ?? '') === '' && $this->isCardBinding($request)) {
        echo json_encode(array('code' => 0));
        return;
      }
      
      $order = self::getOrder($request);
      
      if (!$order) {
        echo json_encode(array('code' => 10));
        return;
      }
      
      $data['code'] = 0;
      
      if (!$this->isCorrectSum($request, $order)) {
        $data['code'] = 11;
      }
      
      if (!$this->isCorrectOrderID($order, $request)) {
        $data['code'] = 10;
      }
      
      if ($order->has_status($this->status_pay)) {
        $data['code'] = 13;
      }
      
      if ($order->has_status('cancelled')) {
        $data['code'] = 20;
      }
      
      echo json_encode($data);
    }
    
    private function processFailAction($request)
    {
      $order = $this->getOrder($request);
      $data['code'] = 0;
      
      if ($order) {
        $order->update_status('wc-pending');
      }
      
      echo json_encode($data);
    }
    
    private function processSuccessAction($request)
    {
      $isCardBinding = $request['InvoiceId'] === '' && !empty($request['AccountId']) && $this->isCardBinding($request);

      if (!$isCardBinding) {
        $order = $this->getOrder($request);
        if (!$order) {
          echo json_encode(array('code' => 10));
          return;
        }

        if (!$this->isCorrectSum($request, $order)) {
          echo json_encode(array('code' => 12));
          return;
        }

        if ($this->enabledDMS == 'yes') {
          $order->update_status($this->DMS_AU_status);
        } else {
          $order->update_status($this->status_pay);
          $order->payment_complete();
          $order->add_order_note(sprintf('Payment approved (TransactionID: %s)', json_encode($request['TransactionId'])));
        }
      }
      
      /** СОЗДАНИЕ ТОКЕНА */
      
      if (!empty($request['AccountId'])) {
        
        $tokens = WC_Payment_Tokens::get_customer_tokens($request['AccountId'], 'wc_tiptoppay_gateway');
        $user_id = $request['AccountId'];
        $result = true;
        
        $year = '20' . substr($request['CardExpDate'], -2);
        $month = substr($request['CardExpDate'], 0, 2);
        
        foreach ($tokens as $token) {
          
          $expiry_year = $token->get_expiry_year('');
          $expiry_month = $token->get_expiry_month('');
          $card_type = $token->get_card_type('');
          $last4 = $token->get_last4('');
          $gateway_id = $token->get_gateway_id('');
          
          if ($gateway_id == 'wc_tiptoppay_gateway' &&
            $last4 == $request['CardLastFour'] &&
            $card_type == $request['CardType'] &&
            $expiry_month == $month &&
            $expiry_year == $year) {
            $result = false;
            break;
          }
        }
        
        if ($result == true) {
          $token = new WC_Payment_Token_CC();
          $token->set_token($request['Token']);
          $token->set_gateway_id('wc_tiptoppay_gateway');
          $token->set_card_type($request['CardType']);
          $token->set_last4($request['CardLastFour']);
          $token->set_expiry_month($month);
          $token->set_expiry_year($year);
          $token->set_user_id($user_id);
          $token->set_default('true');
          $token->save();
        }
        
        if ($isCardBinding) {
          $auth = base64_encode($this->public_id . ":" . $this->api_pass);
          wp_remote_post('https://api.tiptoppay.kz/payments/void', array(
            'timeout' => 30,
            'redirection' => 5,
            'httpversion' => '1.0',
            'blocking' => true,
            'headers' => array('Authorization' => 'Basic ' . $auth, 'Content-Type' => 'application/json'),
            'body' => json_encode(array('TransactionId' => $request['TransactionId'])),
            'cookies' => array()
          ));
        }

      }
      
      /** КОНЕЦ - СОЗДАНИЕ ТОКЕНА */
      
      echo json_encode(array('code' => 0));
    }
    
    private function processRefundAction($request)
    {
      $order = self::getOrder($request);
      if ($order) {
        $order->update_status($this->status_chancel);
      }
      $data['code'] = 0;
      echo json_encode($data);
    }
    
    private function processConfirmAction($request)
    {
      $order = self::getOrder($request);
      if (!$order) {
        echo json_encode(array('code' => 10));
        return;
      }

      if (!$this->isCorrectSum($request, $order)) {
        echo json_encode(array('code' => 12));
        return;
      }

      $order->update_status($this->status_pay);
      echo json_encode(array('code' => 0));
    }
    
    public static function getOrder($request)
    {
      $invoiceId = $request['InvoiceId'] ?? '';
      if ((!is_string($invoiceId) && !is_int($invoiceId)) || !ctype_digit((string) $invoiceId) || (int) $invoiceId <= 0) {
        return false;
      }

      $order = wc_get_order($invoiceId);

      return $order instanceof WC_Order ? $order : false;
    }
    
    private function processReceiptAction($request)
    {
      
      if ($request['Type'] == 'IncomeReturn') {
        $Type = 'возврата прихода';
      } elseif ($request['Type'] == 'Income') {
        $Type = 'прихода';
      }
      $url = $request['Url'];
      $note = 'Ссылка на чек ' . $Type . ': ' . esc_url($url);
      $order = self::getOrder($request);
      if (!$order) {
        echo json_encode(array('code' => 10));
        return;
      }
      $var = $order->add_order_note($note, 1);
      $order->save();
      $data['code'] = 0;
      echo json_encode($data);
      exit;
    }
    
    private function isCorrectSum($request, $order)
    {
      $sum = $request['Amount'] ?? '';
      if (!is_string($sum) || !preg_match('/\A[0-9]+(?:\.[0-9]{1,2})?\z/', $sum)) {
        return false;
      }

      return round((float) $order->get_total(), 2) === (float) $sum;
    }

    private function isCardBinding($request)
    {
      $data = json_decode(stripslashes($request['Data'] ?? ''), true);

      $marker = $data['Metadata']['add_payment_method'] ?? $data['add_payment_method'] ?? null;

      return $marker === 1 || $marker === '1';
    }
    
    private function isCorrectOrderID($order, $request)
    {
      $oid = $request['InvoiceId'];
      $paymentid = $order->get_id();
      
      return round($paymentid, 2) == round($oid, 2);
    }
    
  }
