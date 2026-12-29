<?php

# PHP-RKSV
# Basic class that provides functions for RKSV without a designated signature device
#
# Author: DI Peter Buzanits
# Licence: GPL 3.0

namespace rksvaustria;

class RKSVAustria
{
  const JWS_HEADER = 'eyJhbGciOiJFUzI1NiJ9';   // base64url of {"alg":"ES256"}

  protected $cashBoxID, $AESkey, $certSerial;
  protected $prefix = '_R1-AT1';
  protected $failure = false;
  protected $testmode = false;
  protected $error = '';
  protected $rnr = null;
  protected $sum = null;
  protected $jws_cache = [];   // JWS of the last receipt processed in this run - used for the chain value, if the DEP is not available
  protected $certificates_saved = [];   // serials of certificates already saved in this run
  protected $lock_depth = 0;   // nesting depth of acquire_lock()

  public function __construct($cashBoxID = null, $AESkey = null, $certSerial = null)
  {
    $this->cashBoxID = $cashBoxID ?? $this->get_cashBoxID() ?? $this->cashBoxID;
    $this->AESkey = $AESkey ?? $this->get_AESkey() ?? $this->AESkey;
    $this->certSerial = $certSerial ?? $this->get_certSerial() ?? $this->certSerial;

    if($this->certSerial === null) $this->handle_error();
  }

  public function set_cashBoxID($value) { $this->cashBoxID = $value; }
  public function set_AESkey($value) { $this->AESkey = $value; }
  public function set_sum($value) { $this->sum = $value; }
  public function set_certSerial($value) { $this->certSerial = $value; }
  public function set_prefix($value) { $this->prefix = $value; }

  protected function get_cashBoxID() { return $this->cashBoxID; }
  protected function get_AESkey() { return null; }
  protected function get_sum() { return $this->sum; }  // to be overridden: turnover counter of all receipts BEFORE the current one
  protected function get_existing_certSerial($rnr) { return null; }  // to be overridden
  protected function get_certSerial_from_signer() { return null; }  // to be overridden

  protected function get_certificate_from_signer() { return null; }  // to be overridden
  protected function get_CAs_from_signer() { return null; }  // to be overridden

  // permanent storage of the certificates, so that the DEP contains the right certificate also after a change of the certificate
  // the signer only returns the current one!
  protected function store_certificate($certSerial, $certificate, $CAs) {}   // to be overridden
  protected function get_stored_certificate($certSerial) { return null; }   // to be overridden: return ['Signaturzertifikat' => ..., 'Zertifizierungsstellen' => [...]] or null

  protected function get_data($rnr) { return null; }  // to be overridden, return false when data not found
  protected function get_next_rnr() { return 0; }  // to be overridden: number of the next receipt, 1 (or '' / null) if there is no receipt yet

  // exclusive lock of the cash box, so that two processes cannot use the same receipt number or break the chain
  // the lock must be held from reading the next receipt number until the receipt is stored
  protected function lock() { return true; }   // to be overridden: return true on success, false or an error message otherwise
  protected function unlock() {}   // to be overridden
  protected function get_existing_signature($rnr) { return null; }   // to be overridden
  protected function sign($data) { return 'SIGNATURE'; }  // to be overridden
  
  protected function get_existing_chainValue($rnr) { return null; }   // to be overridden
  protected function update_chainValue($rnr, $value) {}   // to be overridden
  protected function check_signer() { return true; }   // to be overridden
  protected function update_turnoverCounter($value) {}   // to be overridden
  protected function after_sign($data, $signature, $certSerial = null) {}   // to be overridden
  protected function generate_QRcode($code, $data = null) { return null; }   // to be overridden

  protected function init_DEP() {}   // to be overridden
  protected function store_in_DEP($value, $data = null) {}   // to be overridden
  protected function get_data_from_DEP($rnr) { return null; }   // to be overridden

  protected function handle_error($msg = null)
  {
    if($msg === null) $msg = $this->error;
    print "ERROR: $msg" . PHP_EOL;
  }

  // get the exclusive lock of the cash box (see lock())
  // may be nested: only the outermost call calls lock(), only the outermost release_lock() calls unlock()
  // can also be called by the application, if several receipts must be created without another process in between
  public function acquire_lock()
  {
    if($this->lock_depth == 0) {
      $result = $this->lock();
      if($result !== true) {
        $this->error = is_string($result) && $result !== '' ? $result : "could not get the lock for the cash box {$this->cashBoxID}";
        return false;
      }
    }

    $this->lock_depth++;
    return true;
  }

  public function release_lock()
  {
    if($this->lock_depth == 0) return;

    $this->lock_depth--;
    if($this->lock_depth == 0) $this->unlock();
  }

  // initialize cashBox, create start receipt
  public function init_cashBox($data = [])
  {
    if(!$this->acquire_lock()) {
      $this->handle_error();
      return false;
    }

    try {
      // the start receipt has receipt number 1: it must not be created a second time
      // (if it is stored in the DEP, process_receipt() only returns its QR-Code)
      if($this->normalize_rnr($this->get_next_rnr()) > 1) {
        $jws = $this->get_data_from_DEP(1);
        if(!is_string($jws) || $jws === '') {
          $this->error = "the cash box {$this->cashBoxID} already contains receipts - the start receipt cannot be created again";
          $this->handle_error();
          return false;
        }
      }

      $this->init_DEP();

      // create start receipt
      if(!is_array($data)) $data = [];
      $data['rnr'] = 1;
      return $this->process_receipt($data);
    } finally {
      $this->release_lock();
    }
  }

  // process a receipt
  // sign it and save relevant informations, create QR-Code
  //
  // The receipt is calculated and signed exactly once. The resulting JWS (compact) is used for
  // the DEP, the chain value of the next receipt and the QR-Code, so all of them are consistent.
  // The whole process runs under the lock of the cash box (see lock()), returns false if the lock is not available.
  public function process_receipt($data)
  {
    if(!$this->acquire_lock()) {
      $this->handle_error();
      return false;
    }

    try {
      return $this->process_receipt_locked($data);
    } finally {
      $this->release_lock();
    }
  }

  protected function process_receipt_locked($data)
  {
    $this->rnr = null;  // do not remember rnr from last receipt!
    if(!is_array($data)) $data = [];

    if($this->failure && $this->testmode == false)
      if($this->check_signer()) {  // signer is working again!
        $this->failure = false;
        $this->process_nullreceipt();
      }

    // receipt has already been signed and stored in the DEP: reuse it, do not sign again
    if(isset($data['rnr'])) {
      $jws = $this->get_data_from_DEP($data['rnr']);
      if(is_string($jws) && $jws !== '') {
        $this->rnr = $data['rnr'];
        return $this->generate_QRcode($this->jws_to_qr($jws), $data);
      }
    }

    $data = $this->prepare_receipt($data);
    $this->rnr = $data['rnr'];

    $code = $this->get_code($data);
    $jws = $this->sign_receipt($code, $data);   // on failure the JWS contains the failure signature

    $result = $this->store_in_DEP($jws, $data);
    if(strstr((string) $result, 'ERROR')) $this->handle_error($result);

    // chain value of this receipt (needed by the next one) - calculated from the stored JWS
    $this->remember_jws($data['rnr'], $jws);
    $this->update_chainValue($data['rnr'], $this->calc_chainValue($jws));

    if(empty($data['training'])) {
      $this->sum = $data['turnoverCounter'];
      $this->update_turnoverCounter($data['turnoverCounter']);
    }

    return $this->generate_QRcode($this->jws_to_qr($jws), $data);
  }

  // fix all values of a receipt that must not change between creating the code, signing and generating the QR-Code
  protected function prepare_receipt($data)
  {
    // receipt number
    if(!isset($data['rnr']) || $data['rnr'] == null) $data['rnr'] = $this->resolve_rnr();

    // receipt date - determined only once
    if(empty($data['receiptdate'])) $data['receiptdate'] = date('Y-m-d\TH:i:s');
    $data['receiptdate'] = $this->format_receiptdate($data['receiptdate']);

    // turnover counter: sum of all previous receipts (get_sum() must not contain the current one yet) + this receipt
    if(empty($data['training']) && !isset($data['turnoverCounter']))
      $data['turnoverCounter'] = floatval($this->get_sum()) + $this->get_amount_sum($data);

    return $data;
  }

  // get the receipt number for a new receipt, create the start receipt if necessary
  protected function resolve_rnr()
  {
    $rnr = $this->normalize_rnr($this->get_next_rnr());

    if($rnr == 1) {   // start receipt has not been created!
      $this->init_cashBox();   // so create it
      $rnr = 2;
    }

    return $rnr;
  }

  // result of get_next_rnr() as integer
  // '' / null / false (e. g. "select max(rnr) + 1" on an empty table) means: there is no receipt yet -> 1
  protected function normalize_rnr($rnr)
  {
    if($rnr === '' || $rnr === null || $rnr === false) return 1;
    return intval($rnr);
  }

  // sign the code, returns the JWS in compact serialization (header.payload.signature)
  // on failure of the signature device the JWS contains the failure signature according to the RKSV
  protected function sign_receipt($code, $data)
  {
    $jws = false;

    if(!$this->failure) {
      $jws = $this->create_jws($code);

      if($this->is_error_message($jws)) {   // e. g. wrong credentials: this is a failure of the signature device
        $this->handle_error($jws);
        $jws = false;
      } elseif($jws !== false && !$this->is_valid_jws($jws, $code)) {
        $this->error = 'Signature device returned an invalid JWS: ' . print_r($jws, true);
        $this->handle_error();
        $jws = false;
      }
    }

    if($jws === false) {
      $signature = $this->handle_sig_failure();
      $jws = self::JWS_HEADER . '.' . $this->base64url_encode($code) . '.' . $this->urlize($signature);
    } else {
      $parts = explode('.', $jws);
      $signature = $parts[2];
      $this->save_certificate();   // the certificate is needed for the DEP
    }

    $this->after_sign($data, $signature, $this->certSerial);
    return $jws;
  }

  // save the current certificate of the signer with store_certificate(), if it has not been saved before
  protected function save_certificate()
  {
    $serial = (string) $this->certSerial;
    if($serial === '' || isset($this->certificates_saved[$serial])) return;
    $this->certificates_saved[$serial] = true;   // check only once per run

    if($this->get_stored_certificate($serial) !== null) return;

    // only store the certificate of the signer if it really belongs to the serial used in the receipts
    $signer_serial = (string) $this->get_certSerial_from_signer();
    if($signer_serial === '' || strcasecmp($signer_serial, $serial) != 0) return;

    $certificate = $this->get_certificate_from_signer();
    if($certificate === null || $certificate === '') return;

    $CAs = $this->get_CAs_from_signer();
    $this->store_certificate($serial, $certificate, is_array($CAs) ? $CAs : []);
  }

  // get the certificate (and the certificate authorities) for the DEP
  // returns ['Signaturzertifikat' => ..., 'Zertifizierungsstellen' => [...]] or null if it is not available
  protected function get_certificate_info($certSerial)
  {
    $certSerial = (string) $certSerial;

    $result = $this->get_stored_certificate($certSerial);
    if(is_array($result) && !empty($result['Signaturzertifikat'])) {
      if(!isset($result['Zertifizierungsstellen']) || !is_array($result['Zertifizierungsstellen'])) $result['Zertifizierungsstellen'] = [];
      return $result;
    }

    // not stored: the current certificate of the signer can be used, if the serial is the same
    if($certSerial === '' || $this->failure) return null;
    $signer_serial = (string) $this->get_certSerial_from_signer();
    if($signer_serial === '' || strcasecmp($signer_serial, $certSerial) != 0) return null;

    $certificate = $this->get_certificate_from_signer();
    if($certificate === null || $certificate === '') return null;

    $CAs = $this->get_CAs_from_signer();
    if(!is_array($CAs)) $CAs = [];
    $this->store_certificate($certSerial, $certificate, $CAs);

    return ['Signaturzertifikat' => $certificate, 'Zertifizierungsstellen' => $CAs];
  }

  // get the certificate serial (Zertifikat-Seriennummer) from the code inside a JWS
  // it is the second last field of the code, counted from the end, because the cash box ID may contain '_'
  protected function get_certSerial_from_jws($jws)
  {
    $parts = explode('.', (string) $jws);
    if(count($parts) != 3) return null;

    $fields = explode('_', (string) $this->base64url_decode($parts[1]));
    if(count($fields) < 13) return null;

    return $fields[count($fields) - 2];
  }

  public function get_error() { return $this->error; }

  // create the JWS (compact serialization) for the given code
  // may be overridden, if the signature device returns a complete JWS (the header must not be changed then!)
  // returns false on failure
  protected function create_jws($code)
  {
    $signature = $this->sign($code);
    if($signature === false || $signature === null || $signature === '') return false;
    if($this->is_error_message($signature)) return $signature;

    return self::JWS_HEADER . '.' . $this->base64url_encode($code) . '.' . $this->urlize($signature);
  }

  protected function is_error_message($value)
  {
    return is_string($value) && strpos($value, 'ERROR') === 0;
  }

  // check that the JWS has 3 parts and really signs the given code
  protected function is_valid_jws($jws, $code)
  {
    if(!is_string($jws)) return false;

    $parts = explode('.', $jws);
    if(count($parts) != 3) return false;
    if($parts[0] === '' || $parts[2] === '') return false;

    return $parts[1] === $this->base64url_encode($code);
  }

  // build the string for the QR-Code (code_signature) from a JWS
  protected function jws_to_qr($jws)
  {
    $parts = explode('.', $jws);
    if(count($parts) != 3) return false;

    return $this->base64url_decode($parts[1]) . '_' . $this->unurlize($parts[2]);
  }

  protected function remember_jws($rnr, $jws)
  {
    $this->jws_cache = [$rnr => $jws];   // only the last one is needed
  }

  // get the JWS of an existing receipt
  protected function get_stored_jws($rnr)
  {
    if(isset($this->jws_cache[$rnr])) return $this->jws_cache[$rnr];

    $jws = $this->get_data_from_DEP($rnr);
    if(is_string($jws) && $jws !== '') return $jws;

    // neither cached nor stored in the DEP: regenerate it (only correct if the data of the receipt did not change!)
    return $this->get_compact_signed_data(intval($rnr));
  }

  protected function calc_chainValue($data)
  {
    $hash = hash('sha256', (string) $data, true);
    return base64_encode(substr($hash, 0, 8));
  }

  protected function format_receiptdate($receiptdate)
  {
    // convert 2019-12-11 20:15:11 -> 2019-12-11T20:15:11
    if(!strstr($receiptdate, 'T')) $receiptdate = date('Y-m-d\TH:i:s', strtotime($receiptdate));
    return $receiptdate;
  }

  protected function get_amount_sum($data)
  {
    $sum = 0.0;
    foreach(['amount_normal', 'amount_reduced1', 'amount_reduced2', 'amount_null', 'amount_special'] as $key)
      $sum += floatval(str_replace(',', '.', $this->formatnum($data[$key] ?? 0)));

    return $sum;
  }

  public function process_nullreceipt($data = [])
  {
    return $this->process_receipt($data);
  }

  // create the monthly receipt (Monatsbeleg) for the given month: a null receipt that contains the turnover counter
  // at the end of the month. It is dated on the last second of the month, so it clearly belongs to that month.
  // The monthly receipt of December is the yearly receipt (Jahresbeleg) - it has to be printed, checked with the
  // BMF Belegcheck app and kept (see is_year_receipt()).
  // Call it after the last receipt of the month and before the first receipt of the next month.
  public function process_month_receipt($year, $month)
  {
    $year = intval($year);
    $month = intval($month);
    if($month < 1 || $month > 12) {
      $this->handle_error("invalid month $year-$month for the monthly receipt");
      return false;
    }

    $first = mktime(0, 0, 0, $month, 1, $year);
    return $this->process_nullreceipt(['receiptdate' => date('Y-m-t\T23:59:59', $first)]);
  }

  // the monthly receipt of December is the yearly receipt (Jahresbeleg)
  public function is_year_receipt($month)
  {
    return intval($month) == 12;
  }

  public function export_DEP($min_rnr = 1, $max_rnr = null)
  {
    if($max_rnr === null) $max_rnr = $this->normalize_rnr($this->get_next_rnr()) - 1;
    $this->error = '';

    // the receipts are grouped by the certificate they were signed with (Belege-Gruppe), in the order of the receipt number
    // a new group starts whenever the certificate serial in the receipt changes
    $groups = [];
    $serial = null;
    for($rnr = $min_rnr; $rnr <= $max_rnr; $rnr++) {
      $jws = $this->get_stored_jws($rnr);   // regenerates the data if get_data_from_DEP is not implemented
      if($jws === false || $jws === null || $jws === '') continue;

      $receipt_serial = (string) $this->get_certSerial_from_jws($jws);
      if(empty($groups) || strcasecmp($receipt_serial, $serial) != 0) {
        $groups[] = ['serial' => $receipt_serial, 'receipts' => []];
        $serial = $receipt_serial;
      }
      $groups[count($groups) - 1]['receipts'][] = $jws;
    }

    $result = ['Belege-Gruppe' => []];
    $missing = [];
    foreach($groups as $group) {
      $info = $this->get_certificate_info($group['serial']);
      if($info === null) {
        $missing[] = $group['serial'];
        $info = ['Signaturzertifikat' => null, 'Zertifizierungsstellen' => []];
      }

      $result['Belege-Gruppe'][] = ['Signaturzertifikat' => $info['Signaturzertifikat'], 'Zertifizierungsstellen' => $info['Zertifizierungsstellen'],
                                    'Belege-kompakt' => $group['receipts']];
    }

    // the DEP is exported anyway, but it is not complete without the certificates: the caller can check get_error()
    if(!empty($missing))
      $this->error = 'DEP export: no certificate available for the certificate serial(s) ' . implode(', ', array_unique($missing))
                   . ' - implement get_stored_certificate() to keep old certificates';

    return json_encode($result);
  }

  public function save_DEP($file = 'DEP.json', $min_rnr = 1, $max_rnr = null)
  {
    return file_put_contents($file, $this->export_DEP($min_rnr, $max_rnr));
  }

  public function get_AESCheckSum()
  {
    // as in the BMF reference code (AESCheckSum.calcCheckSumFromKey): SHA-256 over the base64 string of the key, first 3 bytes
    $hash = substr(hash('sha256', trim((string) $this->AESkey), true), 0, 3);
    return rtrim(base64_encode($hash), '=');
  }

  public function generate_AESkey()
  {
    return base64_encode(openssl_random_pseudo_bytes(32));
  }

  public function set_failure($flag) { $this->failure = $flag; }
  public function get_failure() { return $this->failure; }

  protected function get_certSerial($rnr = null)
  {
    $certSerial = null;
    if($rnr !== null) $certSerial = $this->get_existing_certSerial($rnr);

    if($certSerial === null) {
      if($this->failure) return null;
      $certSerial = $this->get_certSerial_from_signer();
    }

    return $certSerial;
  }

  // get the signature of a receipt
  // only used for receipts that are not stored in the DEP - new receipts are signed in process_receipt()
  protected function get_signature($data, $url = false)
  {
    $signature = $this->get_existing_signature($data['rnr'] ?? $this->rnr);

    if($signature === null) {
      $jws = $this->sign_receipt($this->get_code($data), $data);
      $parts = explode('.', $jws);
      $signature = $parts[2];
    }

    if($url) return $this->urlize($signature);
    return $this->unurlize($signature);
  }

  // if signature device fails, save signature according to the RKSV
  protected function handle_sig_failure()
  {
    $this->failure = true;
    $result = 'U2ljaGVyaGVpdHNlaW5yaWNodHVuZyBhdXNnZWZhbGxlbg';
    $this->after_sig_failure($result);
    return $result;
  }

  protected function after_sig_failure(&$signature) {}    // to be overridden

  protected function get_signed_data($data)
  {
    if(is_int($data)) $data = $this->get_data($data);   // $data is the rnr of an existing receipt
    if($data === false) return false;

    return $this->get_code($data) . '_' . $this->get_signature($data);
  }

  protected function get_compact_signed_data($data)
  {
    if(is_int($data)) $data = $this->get_data($data);
    if($data === false) return false;

    $code = self::JWS_HEADER . '.' . $this->base64url_encode($this->get_code($data));
    return "$code." . $this->get_signature($data, true);
  }

  protected function get_QRcode($data)
  {
    return $this->generate_QRcode($this->get_signed_data($data), $data);
  }

  protected function update_DEP($data)
  {
    if(is_int($data)) $data = $this->get_data($data);
    if($data === false) return false;

    $result = $this->store_in_DEP($this->get_compact_signed_data($data), $data);
    if(strstr((string) $result, 'ERROR')) $this->handle_error($result);
  }

  // get the string, that is to be saved in the QR-Code - excluding signature
  // does not sign and does not update the turnover counter
  // call prepare_receipt() before, so that rnr, receiptdate and turnoverCounter are fixed and the code is reproducible
  protected function get_code($data = [])
  {
    if(!isset($data['rnr']) || $data['rnr'] == null) {
      if($this->rnr == null) $this->rnr = $this->resolve_rnr();
      $data['rnr'] = $this->rnr;
    }
    $data = $this->prepare_receipt($data);   // only fills in missing values
    $rnr = $data['rnr'];
    $receiptdate = $data['receiptdate'];

    $amount_normal = $this->formatnum($data['amount_normal'] ?? 0);
    $amount_reduced1 = $this->formatnum($data['amount_reduced1'] ?? 0);
    $amount_reduced2 = $this->formatnum($data['amount_reduced2'] ?? 0);
    $amount_null = $this->formatnum($data['amount_null'] ?? 0);
    $amount_special = $this->formatnum($data['amount_special'] ?? 0);
    $amountstr = str_replace('.', ',', "{$amount_normal}_{$amount_reduced1}_{$amount_reduced2}_{$amount_null}_{$amount_special}");

    $training = $data['training'] ?? false;
    $storno = $data['storno'] ?? false;

    // training has priority: training receipts (also training stornos) are not part of the turnover counter
    if($training) $turnoverCounterstr = 'VFJB';
    elseif($storno) $turnoverCounterstr = 'U1RP';
    else $turnoverCounterstr = $this->encryptAES($data['turnoverCounter'], $rnr);

    $chainValue = $this->get_chainValue($rnr - 1);
    return "{$this->prefix}_{$this->cashBoxID}_{$rnr}_{$receiptdate}_{$amountstr}_{$turnoverCounterstr}_{$this->certSerial}_{$chainValue}";
  }

  // chain value (Sig-Voriger-Beleg): first 8 bytes of SHA-256 over the stored JWS (compact) of the receipt $rnr
  protected function get_chainValue($rnr)
  {
    $result = $this->get_existing_chainValue($rnr);
    if($result) return $result;

    if($rnr == 0) $data = $this->get_cashBoxID();   // start receipt
    else $data = $this->get_stored_jws($rnr);

    $result = $this->calc_chainValue($data);

    $this->update_chainValue($rnr, $result);
    return $result;
  }

  public function encryptAES($value, $rnr)
  {
    $bin = pack('J', (int) round($value * 100)); // pack integer into 64-bit big-endian binary string
    $iv = substr(hash('sha256', $this->get_cashBoxID() . $rnr, true), 0, 16);
    return openssl_encrypt($bin, 'AES-256-CTR', base64_decode($this->AESkey), 0, $iv);
  }

  public function decryptAES($ciphertext, $rnr)
  {
    $iv = substr(hash('sha256', $this->get_cashBoxID() . $rnr, true), 0, 16);
    $bin = openssl_decrypt($ciphertext, 'AES-256-CTR', base64_decode($this->AESkey), 0, $iv);
    $unpacked = unpack('J', (string) $bin);
    return intval($unpacked[1] ?? 0) / 100;
  }

  // transform base64 encoding to base64url encoding
  protected function urlize($data)
  {
    return rtrim(str_replace(['+', '/'], ['-', '_'], $data), '=');
  }

  // transform base64url encoding to base64 encoding
  protected function unurlize($data)
  {
    return str_pad(str_replace(['-', '_'], ['+', '/'], $data), ceil(strlen($data)/4) * 4, '=', STR_PAD_RIGHT);
  }

  protected function base64url_encode($data)
  {
    return $this->urlize(base64_encode($data));
  }

  protected function base64url_decode($data)
  {
    return base64_decode($this->unurlize($data));
  }

  protected function formatnum($num)
  {
    $result = number_format(floatval(str_replace(',', '.', $num)), 2, ',', '');

    // PHP < 8.0 returns "-0,00" for tiny negative values, PHP >= 8.0 returns "0,00" - unify to the PHP 8 behaviour
    return $result === '-0,00' ? '0,00' : $result;
  }
}
