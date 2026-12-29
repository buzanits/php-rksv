<?php

# PHP-RKSV
# Example class used by the test script and the test database
# If you create your own application you have to adjust this class to your specific environment
#
# Author: DI Peter Buzanits
# Licence: GPL 3.0

include_once __DIR__ . '/../RKSV/php-rksv-atrust.php';
include_once __DIR__ . '/mysqli.php';
include_once __DIR__ . '/phpqrcode.php';

class Kasse extends \rksvaustria\RKSVATrust
{
  protected $AESkey = 'Tyztuo8QJ56aS35yiRjw8Kt4cwEiPdw33IvqCgevBZM=';
  protected $testmode = true;
  protected $DB;
  // A-Trust system: null = test system; for real operation:
  // protected $atrust_url = \rksvaustria\ATrustREST::URL_PRODUCTION;
  protected $atrust_url = null;
  // seconds to wait for the lock of the cash box, if another process is creating a receipt
  protected $lock_timeout = 30;

  // assignment of the tax rates (in percent) used in the database to the amount fields of the RKSV
  // (Betrag-Satz-Normal 20 %, Betrag-Satz-Ermaessigt-1 10 %, Betrag-Satz-Ermaessigt-2 13 %, Betrag-Satz-Null 0 %, Betrag-Satz-Besonders 19 %)
  protected static $tax_fields = [20 => 'amount_normal', 10 => 'amount_reduced1', 13 => 'amount_reduced2', 0 => 'amount_null', 19 => 'amount_special'];

  public function setDB($db) { $this->DB = $db; }

  // get the gross amounts of an invoice per RKSV amount field
  // returns an array with the keys amount_normal, amount_reduced1, amount_reduced2, amount_null, amount_special
  // or an error message starting with 'ERROR:' if the invoice contains a tax rate that has no RKSV amount field
  public function get_amounts($invoice_id)
  {
    $invoice_id = intval($invoice_id);
    $amounts = $this->DB->query_index_array("select tax, sum(amount*pieceprice*(1+tax/100)) as brutto from invoiceline
                                             where invoice='$invoice_id' group by tax");
    if(!is_array($amounts)) return "ERROR: could not read the invoice lines of invoice $invoice_id: " . $this->DB->get_error();

    $result = [];
    foreach(self::$tax_fields as $field) $result[$field] = 0.0;

    foreach($amounts as $tax => $brutto) {
      $tax = intval($tax);
      if(!array_key_exists($tax, self::$tax_fields))
        return "ERROR: invoice $invoice_id contains the tax rate $tax %, which has no amount field in the RKSV";
      $result[self::$tax_fields[$tax]] += floatval($brutto);
    }

    return $result;
  }

  public function create_start_receipt($data = null)
  {
    // sign start receipt
    if($this->init_cashBox($data) === false) return $this->error;
    return true;
  }

  // get the turnover counter (Umsatzzähler) from all receipts created until now
  // the counter must be the sum of the amounts exactly as they appear on the receipts, so every amount
  // is rounded per invoice and tax rate to 2 decimals (like get_amounts() and formatnum() do) before it is added
  protected function get_sum()
  {
    // i.type='TR' means trainings receipt (Trainingsbuchung) in this test example
    // (i.type is null)-check is needed because NULL<>'TR' is not true in SQL
    $sql = "select l.invoice, l.tax, sum(l.amount*l.pieceprice*(1+l.tax/100)) as brutto
            from invoiceline l, invoice i, rksvreceipt r
            where l.invoice=i.id and i.id=r.invoice and (i.type is null or i.type<>'TR')
            group by l.invoice, l.tax";
    $rows = $this->DB->query_arrays($sql);

    $cents = 0;   // sum in integer cents, so that no floating point errors accumulate over many receipts
    foreach($rows as $row) {
      $amount = floatval(str_replace(',', '.', $this->formatnum($row['brutto'])));
      $cents += (int) round($amount * 100);
    }

    return $cents / 100;
  }

  // get the data from a receipt with a given rnr (laufende Nummer) in the format that the RKSVAustria class needs it
  protected function get_data($rnr)
  {
    $invoice = $this->DB->query_list("select i.*, r.rdate from invoice i, rksvreceipt r where r.invoice=i.id and r.rnr='$rnr'");
    if($invoice === null || sizeof($invoice) == 0) return ['rnr' => $rnr];

    $amounts = $this->get_amounts($invoice['id']);
    if(!is_array($amounts)) $this->handle_error($amounts);

    $result = array_merge(['IID' => $invoice['id']], $amounts,
                          ['invoicedate' => date('Y-m-d\TH:i:s', strtotime($invoice['created'])), 'receiptdate' => date('Y-m-d\TH:i:s', strtotime($invoice['rdate'])),
                           'rnr' => $rnr]);
    return $result;
  }

  // number of the next receipt, 1 if there is no receipt yet
  protected function get_next_rnr()
  {
    $result = $this->DB->query_value("select coalesce(max(rnr), 0) + 1 from rksvreceipt");
    if($result === '' || $result === null) $this->handle_error('ERROR: could not read the next receipt number: ' . $this->DB->get_error());

    return intval($result);
  }

  // exclusive lock of the cash box with a MySQL user lock (GET_LOCK), held while a receipt is created
  // the lock belongs to the database connection, so it is also released if the script ends (e. g. by exit in handle_error)
  protected function lock()
  {
    $name = $this->DB->escape($this->lock_name());
    $timeout = intval($this->lock_timeout);

    if($this->DB->query_value("select get_lock('$name', $timeout)") == 1) return true;
    return "ERROR: could not get the lock '$name' within $timeout seconds - is another process creating receipts?";
  }

  protected function unlock()
  {
    $name = $this->DB->escape($this->lock_name());
    $this->DB->query_value("select release_lock('$name')");
  }

  // MySQL lock names may have up to 64 characters
  protected function lock_name()
  {
    return substr('phprksv_' . $this->cashBoxID, 0, 64);
  }

  // save signature and other data to our test database after signature is received
  protected function after_sign($data, $signature, $certSerial = null)
  {
    $id = $data['IID'] ?? '';
    $id = ($id == '') ? 'null' : intval($id);

    $rdate = $data['receiptdate'] ?? date('Y-m-d H:i:s');
    $rnr = intval($data['rnr'] ?? $this->rnr);
    $certSerial = $certSerial ?? $data['certSerial'] ?? $this->certSerial ?? $this->get_certSerial($rnr);

    $rdate = $this->DB->escape((string) $rdate);
    $signature = $this->DB->escape((string) $signature);
    $certSerial = $this->DB->escape((string) $certSerial);

    // fails, if the receipt number (or the invoice) already exists (unique keys in rksvreceipt)
    if($this->DB->query("insert into rksvreceipt (invoice, rdate, signature, certSerial, rnr) values ($id, '$rdate', '$signature', '$certSerial', '$rnr')") != 0)
      $this->handle_error("ERROR: could not store receipt $rnr: " . $this->DB->get_error());
  }

  protected function generate_QRcode($code, $data = null)
  {
    $rnr = $data['rnr'] ?? $this->rnr;

    $dir = __DIR__ . '/tmp/';
    if(is_array($data) && array_key_exists('IID', $data)) $file = $dir . "qrcode_invoice_{$data['IID']}.png";
    elseif($rnr) $file = $dir . "qrcode_nullreceipt_$rnr.png";
    else $file = $dir . 'qrcode.png';

    // Generate the QR code
    QRcode::png($code, $file);
    return $file;
  }

  protected function get_existing_signature($rnr)
  {
    $result = $this->DB->query_value("select signature from rksvreceipt where rnr='$rnr'");
    if($result == '') return null;
    return $result;
  }

  protected function get_existing_certSerial($rnr)
  {
    $result = $this->DB->query_value("select certSerial from rksvreceipt where rnr='$rnr'");
    if($result == '') return null;
    return $result;
  }

  protected function get_existing_chainValue($rnr)
  {
    $result = $this->DB->query_value("select chainValue from rksvreceipt where rnr='$rnr'");
    if($result == '') return null;
    return $result;
  }

  protected function update_chainValue($rnr, $value)
  {
    $this->DB->query("update rksvreceipt set chainValue='$value' where rnr='$rnr'");
  }

  protected function handle_error($msg = null)
  {
    if($msg === null) $msg = $this->error;

    print $msg;
    exit;
  }

  protected function store_in_DEP($value, $data = null)
  {
    $rnr = $data['rnr'] ?? $this->rnr;
    $clause = !empty($data['IID']) ? "invoice='{$data['IID']}'" : "rnr='$rnr'";

    $this->DB->query("update rksvreceipt set dep='$value' where $clause");

    return true;
  }

  // keep the certificates in the table rksvcertificate, so that the DEP export can assign the right certificate
  // to the receipts also after a change of the certificate (A-Trust only returns the current one)
  // if the table does not exist (older database), the queries fail silently and the current certificate is used
  protected function store_certificate($certSerial, $certificate, $CAs)
  {
    $serial = $this->DB->escape((string) $certSerial);
    $cert = $this->DB->escape((string) $certificate);
    $cas = $this->DB->escape((string) json_encode(array_values($CAs)));

    $this->DB->query("insert ignore into rksvcertificate (certSerial, certificate, CAs) values ('$serial', '$cert', '$cas')");
  }

  protected function get_stored_certificate($certSerial)
  {
    $serial = $this->DB->escape((string) $certSerial);
    $row = $this->DB->query_list("select certificate, CAs from rksvcertificate where certSerial='$serial'");
    if(!is_array($row) || empty($row['certificate'])) return null;

    $CAs = json_decode((string) $row['CAs'], true);
    return ['Signaturzertifikat' => $row['certificate'], 'Zertifizierungsstellen' => is_array($CAs) ? $CAs : []];
  }

  protected function get_data_from_DEP($rnr)
  {
    $rnr = intval($rnr);
    $result = $this->DB->query_value("select dep from rksvreceipt where rnr='$rnr'");

    if($result == '') return null;
    return $result;
  }
}
