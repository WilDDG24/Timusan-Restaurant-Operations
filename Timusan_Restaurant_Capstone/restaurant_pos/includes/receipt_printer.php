<?php

function escpos_line(string $left, string $right, int $width = 42): string
{
  $cleanLeft = preg_replace('/[^\x20-\x7E]/', '', $left) ?? '';
  $cleanRight = preg_replace('/[^\x20-\x7E]/', '', $right) ?? '';
  $maxLeft = max(1, $width - strlen($cleanRight) - 1);
  if (strlen($cleanLeft) > $maxLeft) {
    $cleanLeft = substr($cleanLeft, 0, $maxLeft);
  }
  $spaces = max(1, $width - strlen($cleanLeft) - strlen($cleanRight));
  return $cleanLeft . str_repeat(' ', $spaces) . $cleanRight . "\n";
}

/**
 * Builds an ESC/POS receipt payload and appends the cash-drawer kick pulse
 * (\x1B\x70\x00\x19\xFA) when $openDrawer is true.
 */
function build_escpos_receipt(array $order, array $items, bool $openDrawer = true): string
{
  $esc = "\x1B";
  $gs = "\x1D";

  $out = $esc . "@"; // Initialize printer
  $out .= $esc . "a\x01"; // Center align
  $out .= $esc . "E\x01"; // Bold on
  $out .= "TIMUSAN RESTAURANT\n";
  $out .= $esc . "E\x00"; // Bold off
  $out .= "OFFICIAL CUSTOMER RECEIPT\n";
  $out .= "ORDER #" . (int)$order['id'] . "\n";
  $out .= str_repeat('-', 42) . "\n";

  $out .= $esc . "a\x00"; // Left align
  $out .= escpos_line('Date:', date('M j, Y g:i A', strtotime((string)$order['paid_at'])));
  $out .= escpos_line('Table:', (string)($order['table_name'] ?? 'Takeout'));
  $out .= escpos_line('Waiter:', (string)($order['waiter_name'] ?? ''));
  $out .= escpos_line('Cashier:', (string)($order['cashier_name'] ?? ''));
  $out .= str_repeat('-', 42) . "\n";

  foreach ($items as $item) {
    $label = (int)$item['quantity'] . 'x ' . (string)$item['name'];
    $price = 'PHP ' . number_format((float)$item['line_total'], 2);
    $out .= escpos_line($label, $price);
  }

  $out .= str_repeat('-', 42) . "\n";
  $out .= $esc . "E\x01";
  $out .= escpos_line('TOTAL', 'PHP ' . number_format((float)$order['total'], 2));
  $out .= $esc . "E\x00";
  $out .= escpos_line('Received', 'PHP ' . number_format((float)$order['amount_received'], 2));
  $out .= escpos_line('Change', 'PHP ' . number_format((float)$order['change_amount'], 2));
  $out .= escpos_line('Method', strtoupper((string)$order['payment_method']));
  $out .= str_repeat('-', 42) . "\n";

  $out .= $esc . "a\x01";
  $out .= "Thank you for dining with us!\n\n\n";
  $out .= $gs . "V\x41\x03"; // Partial paper cut

  if ($openDrawer) {
    // Pin 2 cash drawer kick pulse: 50ms ON (0x19 * 2ms), 500ms OFF (0xFA * 2ms)
    $out .= $esc . "p\x00\x19\xFA";
  }

  return $out;
}

/**
 * Sends receipt bytes (and cash drawer signal) to RECEIPT_PRINTER_SHARE when configured;
 * otherwise falls back cleanly to the browser print dialog.
 */
function send_receipt_and_open_drawer(array $order, array $items, bool $openDrawer): array
{
  $share = getenv('RECEIPT_PRINTER_SHARE');
  if ($share === false || trim($share) === '') {
    return [
      'sent' => false,
      'mode' => 'browser',
      'drawer_requested' => $openDrawer,
      'message' => $openDrawer
        ? 'Print receipt to trigger the cash drawer via your Windows printer driver (or set RECEIPT_PRINTER_SHARE for direct ESC/POS).'
        : 'Using browser print dialog (configure RECEIPT_PRINTER_SHARE for direct ESC/POS).',
    ];
  }

  $payload = build_escpos_receipt($order, $items, $openDrawer);
  $bytes = @file_put_contents(trim($share), $payload);
  if ($bytes === false) {
    return [
      'sent' => false,
      'mode' => 'browser',
      'drawer_requested' => $openDrawer,
      'message' => 'Could not reach printer share (' . trim($share) . '). Falling back to browser print dialog.',
    ];
  }

  return [
    'sent' => true,
    'mode' => 'escpos',
    'drawer_requested' => $openDrawer,
    'message' => $openDrawer
      ? 'Receipt sent to printer and cash drawer electrical kick signal triggered.'
      : 'Receipt sent directly to thermal printer.',
  ];
}
