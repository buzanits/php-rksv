<?php

# PHP-RKSV
# Example script that reads invoices from a mysql database and signs them
#
# Author: DI Peter Buzanits
# Licence: GPL 3.0

include_once 'kasse.php';

// create the monthly receipts (Monatsbelege) of all months that have already ended, also if there were no invoices
// in the last months. Set to false, if this script must not create receipts without invoices.
$close_months_until_now = true;

$DB = new Mysql_access('localhost', 'myusername', 'mypassword', 'phprksv');

$kasse = new Kasse('u123456789', '123456789', '1');
$kasse->setDB($DB);


// month (YYYYMM) of the last receipt in the database, null if there is none
function last_receipt_month($DB)
{
  $rdate = $DB->query_value("select max(rdate) from rksvreceipt");
  if($rdate == '') return null;
  return date('Ym', strtotime($rdate));
}

// last second of a month (YYYYMM) in the format of the database
function month_end($ym)
{
  return date('Y-m-t 23:59:59', mktime(0, 0, 0, intval(substr($ym, 4, 2)), 1, intval(substr($ym, 0, 4))));
}

function next_month($ym)
{
  return date('Ym', mktime(0, 0, 0, intval(substr($ym, 4, 2)) + 1, 1, intval(substr($ym, 0, 4))));
}

function previous_month($ym)
{
  return date('Ym', mktime(0, 0, 0, intval(substr($ym, 4, 2)) - 1, 1, intval(substr($ym, 0, 4))));
}

// the month is closed, if its monthly receipt (null receipt on the last second of the month) exists
function month_closed($DB, $ym)
{
  return $DB->query_value("select count(*) from rksvreceipt where invoice is null and rdate='" . month_end($ym) . "'") > 0;
}

// create the monthly receipts of all months from the month of the last receipt until $until_ym (including)
// every month gets its own monthly receipt, also months without any turnover
function close_months($kasse, $DB, $until_ym)
{
  $ym = last_receipt_month($DB);
  if($ym === null) return;   // no start receipt yet

  for(; $ym <= $until_ym; $ym = next_month($ym)) {
    if(month_closed($DB, $ym)) continue;

    $year = substr($ym, 0, 4);
    $month = substr($ym, 4, 2);
    print "\n\n********* monthly receipt $year-$month ********************\n";
    $qrfile = $kasse->process_month_receipt($year, $month);

    if($kasse->is_year_receipt($month))
      print "Yearly receipt (Jahresbeleg) $year created: print it ($qrfile), check it with the BMF Belegcheck app " .
            "until February 15th and keep it for 7 years!" . PHP_EOL;
  }
}


// Sperre der Kasse für den ganzen Lauf: ein zweiter, gleichzeitiger Lauf wartet, bis dieser fertig ist.
// Sonst könnten beide dieselben Rechnungen lesen und doppelt signieren oder beide einen Startbeleg anlegen.
// Die Sperre gilt auch für process_receipt() (verschachtelt), sie wird beim Ende des Skripts automatisch freigegeben.
if(!$kasse->acquire_lock()) {
  print $kasse->get_error() . PHP_EOL;
  exit;
}

// Startbeleg mit Datum 1. 10. 2017 anlegen
if($DB->query_value("select count(*) from rksvreceipt") == 0) {
  $result = $kasse->create_start_receipt(['receiptdate' => '2017-10-01 10:00:00']);
  if($result !== true) {
    print "ERROR: $result";
    exit;
  }
}


$kassenfehler = false;

// the invoices must be signed in chronological order, so that the chain of receipts and the monthly receipts are correct
$invoices = $DB->query_arrays("select * from invoice where id not in (select invoice from rksvreceipt where invoice is not null)
                               order by invoicedate, id");
foreach($invoices as $invoice) {
  print "\n\n********* signing invoice {$invoice['id']} ********************\n";

  $invoice_month = date('Ym', strtotime($invoice['invoicedate']));

  // a month that already has its monthly receipt must not get further receipts
  if(month_closed($DB, $invoice_month)) {
    print "ERROR: invoice {$invoice['id']} is dated {$invoice['invoicedate']}, but the monthly receipt of this month already exists" .
          PHP_EOL . "invoice {$invoice['id']} skipped" . PHP_EOL;
    continue;
  }

  $amounts = $kasse->get_amounts($invoice['id']);
  if(!is_array($amounts)) {
    // Rechnung mit unbekanntem Steuersatz nicht signieren, damit kein falscher Beleg entsteht
    print $amounts . PHP_EOL . "invoice {$invoice['id']} skipped" . PHP_EOL;
    continue;
  }

  // Monatsbelege für alle abgelaufenen Monate vor dieser Rechnung erstellen
  close_months($kasse, $DB, previous_month($invoice_month));

  $data = array_merge(['IID' => $invoice['id']], $amounts,
                      ['receiptdate' => date('Y-m-d\TH:i:s', strtotime($invoice['invoicedate']))]);

  if($invoice['type'] == 'ER') {
    $kasse->set_failure(true);    // Signatureinheit ausgefallen
    $kassenfehler = true;         // merken!
  } else {
    $kasse->set_failure(false);
    if($kassenfehler) $kasse->process_nullreceipt(['receiptdate' => $invoice['invoicedate']]);   // nach Ausfall ein Nullbeleg!
    $kassenfehler = false;
  }

  if($invoice['type'] == 'TR') $data['training'] = true;   // Trainingsbeleg
  elseif($invoice['type'] == 'ST') $data['storno'] = true;   // Stornobeleg

  $kasse->process_receipt($data);
}

// Monatsbelege für alle abgelaufenen Monate bis heute erstellen
if($close_months_until_now) close_months($kasse, $DB, previous_month(date('Ym')));

$kasse->release_lock();
print 'Fertig!' . PHP_EOL;
