<?php

# PHP-RKSV
# provides RKSV functions using the A-Trust service for signatures
#
# Author: DI Peter Buzanits
# Licence: GPL 3.0

namespace rksvaustria;

include_once __DIR__ . '/rest.php';
include_once __DIR__ . '/php-rksv.php';

// rest application for use with A-Trust
class ATrustREST extends REST_Application
{
  // base URLs of the A-Trust a.sign RK HSM REST-API (see https://docs.a-trust.at/apis/RKHSM/system)
  // receipts signed with the test system are NOT valid for real operation!
  const URL_TEST = 'https://hs-abnahme.a-trust.at/asignrkonline/v2/';
  const URL_PRODUCTION = 'https://rksv.a-trust.at/asignrkonline/v2/';

  protected $url = self::URL_TEST;
  protected $headers = ['Content-Type: application/json'];
  protected $password;

  // $url: base URL of the API, null = test system (URL_TEST)
  public function __construct($username, $password, $no_ssl_verify = false, $url = null)
  {
    parent::__construct($url, $no_ssl_verify);
    $this->url = rtrim((string) $this->url, '/') . "/$username/";
    $this->password = $password;
  }

  public function get_url() { return $this->url; }

  public function get_signature($data)
  {
    return $this->post('Sign/JWS', ['password' => $this->password, 'jws_payload' => $data]);
  }

  public function get_certificate()
  {
    return $this->get('Certificate');
  }

  public function get_ZDA()
  {
    return $this->get('ZDA');
  }
}


class RKSVATrust extends RKSVAustria
{
  protected $username;
  protected $password;
  protected $error;
  protected $certificate_cache;
  protected $no_ssl_verify = false;   // true: do not verify SSL certificates of the A-Trust server

  // base URL of the A-Trust API: null = test system (ATrustREST::URL_TEST)
  // for real operation use ATrustREST::URL_PRODUCTION - either as constructor parameter or by overriding this property in a subclass
  protected $atrust_url = null;

  public function __construct($username = null, $password = null, $cashBoxID = null, $AESkey = null, $certSerial = null, $no_ssl_verify = false, $atrust_url = null)
  {
    if($username) $this->username = $username;
    if($password) $this->password = $password;
    $this->no_ssl_verify = (bool) $no_ssl_verify;
    if($atrust_url) $this->atrust_url = $atrust_url;   // must be set before parent::__construct(), which may already call the API

    parent::__construct($cashBoxID, $AESkey, $certSerial);

    $this->set_prefix('_R1-' . $this->get_ZDA());
  }

  // REST client for the configured A-Trust system
  protected function get_rest()
  {
    return new ATrustREST($this->username, $this->password, $this->no_ssl_verify, $this->atrust_url);
  }

  // true, if the test system of A-Trust is used (receipts are not valid for real operation)
  public function is_test_system()
  {
    return $this->get_rest()->get_url() === ATrustREST::URL_TEST . "$this->username/";
  }

  // returns only the signature part of the JWS (base64url)
  protected function sign($data)   //  override from superclass
  {
    $jws = $this->create_jws($data);
    if($jws === false || $this->is_error_message($jws)) return $jws;

    $parts = explode('.', $jws);
    return $parts[2];
  }

  // returns the complete JWS from A-Trust - header and payload must be used unchanged, otherwise the signature is invalid
  protected function create_jws($data)   //  override from superclass
  {
    $rest = $this->get_rest();
    $result = $rest->get_signature($data);

    $error = $rest->get_error();
    if(strstr(print_r($error, true), 'statuscode 401')) return 'ERROR: Username or password for A-Trust wrong!';

    if(strstr(print_r($result, true), 'ERROR')) {
      $this->error = $result;
      return false;
    }

    if(!is_array($result) || !array_key_exists('result', $result)) {
      $this->error = '"result" has not been returned in: ' . print_r($result, true);
      return false;
    }

    $jws = (string) $result['result'];
    if(!$this->is_valid_jws($jws, $data)) {
      $this->error = 'Unexpected "result" (JWS with 3 parts over the sent payload expected) in: ' . print_r($result, true);
      return false;
    }

    return $jws;
  }

  // get the certificate informations from A-Trust
  // used by the next 3 functions
  protected function get_certificate($key)
  {
    if($this->certificate_cache !== null) {
      $result = $this->certificate_cache;
    } else {
      $rest = $this->get_rest();
      $result = $rest->get_certificate();
    }

    if(strstr(print_r($result, true), 'ERROR')) {
      $this->error = $result;
      return null;
    }

    if(!is_array($result) || !array_key_exists($key, $result)) {
      $this->error = "'$key' has not been returned in: " . print_r($result, true);
      return null;
    }

    $this->certificate_cache = $result;
    return $result[$key];
  }

  protected function get_certSerial_from_signer() { return $this->get_certificate('ZertifikatsseriennummerHex'); }
  protected function get_certificate_from_signer() { return $this->get_certificate('Signaturzertifikat'); }
  protected function get_CAs_from_signer() { return $this->get_certificate('Zertifizierungsstellen'); }

  // check, if the signature device (i. e. the A-Trust REST-API) ist working (after a previous failure)
  protected function check_signer()
  {
    $this->error = '';
    $serial = $this->get_certSerial_from_signer();
    if($this->error) return false;
    if($serial == '') return false;

    return true;
  }

  protected function get_ZDA()
  {
    $rest = $this->get_rest();
    $result = $rest->get_ZDA();

    if(strstr(print_r($result, true), 'ERROR')) {
      $this->error = $result;
      return 'AT1';   // default value
    }

    if(!is_array($result) || !array_key_exists('zdaid', $result)) {
      $this->error = '"zdaid" has not been returned in: ' . print_r($result, true);
      return 'AT1';   // default value
    }

    return $result['zdaid'];
  }

  public function get_error() { return $this->error; }
}
