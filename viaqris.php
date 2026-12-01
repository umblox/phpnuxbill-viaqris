<?php

/**
 * PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *
 * Payment Gateway viaqris.gmcloud.xx.kg
 * Patched: MySQL GET_LOCK + Atomic Conditional Claim (Anti Double/Triple Charge),
 *          Safe Telegram Helper, Exact Trx Lookup & Real Invoice Capture.
 **/

if (!function_exists('viaqris_send_telegram')) {
    function viaqris_send_telegram($msg)
    {
        try {
            if (class_exists('Message') && method_exists('Message', 'sendTelegram')) {
                @Message::sendTelegram($msg);
            } elseif (function_exists('sendTelegram')) {
                @sendTelegram($msg);
            }
        } catch (Throwable $e) {
        }
    }
}

if (!function_exists('viaqris_resolve_invoice_number')) {
    function viaqris_resolve_invoice_number($recharge_result, $user, $trx)
    {
        if (is_string($recharge_result) && trim($recharge_result) !== '' && stripos(trim($recharge_result), 'INV-') === 0) {
            return trim($recharge_result);
        }
        if (is_numeric($recharge_result) && (int) $recharge_result > 0) {
            try {
                $t_row = ORM::for_table('tbl_transactions')->find_one((int) $recharge_result);
                if ($t_row && !empty($t_row['invoice'])) {
                    return (string) $t_row['invoice'];
                }
            } catch (Throwable $e) {
            }
        }
        try {
            $latest = ORM::for_table('tbl_transactions')
                ->where('username', $user['username'])
                ->order_by_desc('id')
                ->find_one();
            if ($latest && !empty($latest['invoice'])) {
                return (string) $latest['invoice'];
            }
        } catch (Throwable $e) {
        }
        return !empty($trx['trx_invoice']) ? (string) $trx['trx_invoice'] : ('INV-' . (int) $trx['id']);
    }
}

if (!function_exists('viaqris_atomic_claim_and_recharge')) {
    /**
     * Eksekusi aktivasi paket secara ATOMIK & SERIALIZED di level MySQL.
     * Menjamin 1 baris tbl_payment_gateway mustahil menjalankan Package::rechargeUser() > 1x
     * meskipun webhook, retry webhook, polling web, dan Mobile API masuk bersamaan.
     *
     * @return array ['result' => 'success'|'already_paid'|'not_unpaid'|'failed', 'invoice' => string, 'status' => int]
     */
    function viaqris_atomic_claim_and_recharge(&$trx, $user, $channel_label, $paid_payload)
    {
        $trx_id            = (int) $trx['id'];
        $db                = ORM::get_db();
        $lock_key          = 'phpnuxbill_pg_trx_' . $trx_id;
        $lock_held         = false;
        $pre_claimed       = false;
        $is_custom_balance = (trim((string) ($trx['routers'] ?? '')) === 'Custom Balance');

        try {
            // 1. Acquire named lock per-transaksi di MySQL (tunggu maks 10 detik bila request paralel sedang memproses)
            try {
                $stLock = $db->prepare('SELECT GET_LOCK(?, 10)');
                $stLock->execute([$lock_key]);
                $lock_held = ((int) $stLock->fetchColumn() === 1);
            } catch (Throwable $e) {
                $lock_held = false;
            }

            // 2. Baca status TERBARU langsung dari database (bukan dari objek memori lama)
            $stFresh = $db->prepare('SELECT status, trx_invoice, paid_date FROM tbl_payment_gateway WHERE id = ? LIMIT 1');
            $stFresh->execute([$trx_id]);
            $fresh = $stFresh->fetch(PDO::FETCH_ASSOC);
            if (!$fresh) {
                return ['result' => 'failed', 'invoice' => '', 'status' => 0];
            }

            $fresh_status = (int) ($fresh['status'] ?? 0);
            if ($fresh_status === 2) {
                $trx->status = 2;
                if (!empty($fresh['trx_invoice'])) {
                    $trx->trx_invoice = $fresh['trx_invoice'];
                }
                if (!empty($fresh['paid_date'])) {
                    $trx->paid_date = $fresh['paid_date'];
                }
                return [
                    'result'  => 'already_paid',
                    'invoice' => (string) ($fresh['trx_invoice'] ?? ''),
                    'status'  => 2
                ];
            }

            if ($fresh_status !== 1) {
                $trx->status = $fresh_status;
                return [
                    'result'  => 'not_unpaid',
                    'invoice' => (string) ($fresh['trx_invoice'] ?? ''),
                    'status'  => $fresh_status
                ];
            }

            $now = date('Y-m-d H:i:s');

            // 3. Klaim atomik di DB SEBELUM memanggil Package::rechargeUser()
            // Catatan: Untuk 'Custom Balance', Package::rechargeCustomBalance() mencari status='1' di DB,
            // sehingga proteksinya dijamin oleh MySQL GET_LOCK di atas, lalu status diubah ke 2 sebelum lock dilepas.
            if (!$is_custom_balance) {
                $stClaim = $db->prepare('UPDATE tbl_payment_gateway SET status = 2, paid_date = ? WHERE id = ? AND status = 1');
                $stClaim->execute([$now, $trx_id]);
                if ($stClaim->rowCount() === 0) {
                    $stRecheck = $db->prepare('SELECT status, trx_invoice FROM tbl_payment_gateway WHERE id = ? LIMIT 1');
                    $stRecheck->execute([$trx_id]);
                    $rc          = $stRecheck->fetch(PDO::FETCH_ASSOC) ?: [];
                    $rc_status   = (int) ($rc['status'] ?? 2);
                    $trx->status = $rc_status;
                    return [
                        'result'  => ($rc_status === 2) ? 'already_paid' : 'not_unpaid',
                        'invoice' => (string) ($rc['trx_invoice'] ?? ''),
                        'status'  => $rc_status
                    ];
                }
                $pre_claimed = true;
            }

            // 4. Pastikan global $trx di memori TIDAK berstatus 2 selama Package::rechargeUser() berjalan
            // (Package::rechargeUser memiliki guard: if ($trx && $trx['status'] == 2) return;)
            $had_global_trx  = array_key_exists('trx', $GLOBALS);
            $prev_global_trx = $had_global_trx ? $GLOBALS['trx'] : null;
            $GLOBALS['trx']  = null;

            $recharge_res = false;
            try {
                $safe_channel = trim((string) $channel_label) !== '' ? trim((string) $channel_label) : 'QRIS';
                $recharge_res = Package::rechargeUser(
                    $user['id'],
                    $trx['routers'],
                    $trx['plan_id'],
                    $trx['gateway'],
                    $safe_channel
                );
            } catch (Throwable $e) {
                $recharge_res = false;
                error_log('ViaQris atomic recharge exception for TRX #' . $trx_id . ': ' . $e->getMessage());
            } finally {
                if ($had_global_trx) {
                    $GLOBALS['trx'] = $prev_global_trx;
                } else {
                    unset($GLOBALS['trx']);
                }
            }

            // 5. Rollback bila aktivasi gagal agar tagihan bisa dicoba ulang secara sah
            if (empty($recharge_res)) {
                if ($pre_claimed) {
                    try {
                        $stRb = $db->prepare('UPDATE tbl_payment_gateway SET status = 1, paid_date = NULL WHERE id = ? AND status = 2');
                        $stRb->execute([$trx_id]);
                    } catch (Throwable $e) {
                    }
                }
                return ['result' => 'failed', 'invoice' => '', 'status' => 1];
            }

            // 6. Simpan metadata pembayaran & nomor invoice asli
            $invoice_no = viaqris_resolve_invoice_number($recharge_res, $user, $trx);
            $paid_json  = is_string($paid_payload) ? $paid_payload : json_encode($paid_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $stFinish = $db->prepare(
                'UPDATE tbl_payment_gateway
                 SET pg_paid_response = ?, payment_method = ?, payment_channel = ?, paid_date = ?, trx_invoice = ?, status = 2
                 WHERE id = ?'
            );
            $stFinish->execute([$paid_json, 'ViaQris', 'QRIS', $now, $invoice_no, $trx_id]);

            $trx->pg_paid_response = $paid_json;
            $trx->payment_method   = 'ViaQris';
            $trx->payment_channel  = 'QRIS';
            $trx->paid_date        = $now;
            $trx->trx_invoice      = $invoice_no;
            $trx->status           = 2;

            return ['result' => 'success', 'invoice' => $invoice_no, 'status' => 2];
        } finally {
            if ($lock_held) {
                try {
                    $stRel = $db->prepare('SELECT RELEASE_LOCK(?)');
                    $stRel->execute([$lock_key]);
                } catch (Throwable $e) {
                }
            }
        }
    }
}

function viaqris_validate_config()
{
    global $config;
    if (empty($config['viaqris_api_url'])) {
        viaqris_send_telegram("viaqris payment gateway not configured");
        r2(U . 'order/package', 'w', Lang::T("Admin has not yet setup viaqris payment gateway, please tell admin"));
    }
}

function viaqris_show_config()
{
    global $ui, $config;
    $ui->assign('_title', 'viaqris - Payment Gateway');
    $ui->display('viaqris.tpl');
}

function viaqris_save_config()
{
    global $admin, $_L;
    $viaqris_merchant = _post('viaqris_merchant');
    $viaqris_api_key  = _post('viaqris_api_key');
    $viaqris_api_url  = _post('viaqris_api_url');

    $settings = [
        'viaqris_merchant' => $viaqris_merchant,
        'viaqris_api_key'  => $viaqris_api_key,
        'viaqris_api_url'  => $viaqris_api_url,
    ];
    foreach ($settings as $key => $val) {
        $d = ORM::for_table('tbl_appconfig')->where('setting', $key)->find_one();
        if (!$d) {
            $d          = ORM::for_table('tbl_appconfig')->create();
            $d->setting = $key;
        }
        $d->value = $val;
        $d->save();
    }

    _log('[' . $admin['username'] . ']: viaqris ' . Lang::T('Settings_Saved_Successfully'), 'Admin', $admin['id']);

    r2(U . 'paymentgateway/viaqris', 's', Lang::T('Settings_Saved_Successfully'));
}

function viaqris_create_transaction($trx, $user)
{
    global $config;

    $timestamp  = round(microtime(true) * 1000);
    $expiry     = date('c', strtotime('+60 minutes'));
    $kunciEntri = "trx-{$trx['id']}-{$timestamp}";

    $data = [
        'kunciEntri' => $kunciEntri,
        'dataBaru'   => [
            'penjual'                     => $config['viaqris_merchant'],
            'jenis'                       => "jasa",
            'tanggal'                     => date('c'),
            'nama'                        => $user['fullname'],
            'email'                       => (empty($user['email'])) ? $user['username'] . '@' . $_SERVER['HTTP_HOST'] : $user['email'],
            'telepon'                     => $user['phonenumber'],
            'pesan'                       => "Pembayaran Paket: {$trx['plan_name']}",
            'nama_transaksi'              => $trx['plan_name'],
            'harga_transaksi'             => (string) $trx['price'],
            'metode_pembayaran_transaksi' => "QRIS",
            'status_pembayaran_transaksi' => "Belum Bayar",
            'kedaluwarsa'                 => $expiry,
        ]
    ];

    $headers = [
        'Content-Type: application/json',
        'X-API-Token: ' . $config['viaqris_api_key']
    ];

    $response      = Http::postJsonData($config['viaqris_api_url'], $data, $headers);
    $result        = json_decode($response, true);
    $pesanBerhasil = "Data untuk '{$kunciEntri}' berhasil diproses!";

    if (
        ($result && isset($result['success']) && $result['success']) ||
        ($result && isset($result['message']) && $result['message'] === $pesanBerhasil)
    ) {
        $idTransaksi    = $kunciEntri;
        $urlDetail      = $config['viaqris_api_url'] . '?id=' . urlencode($idTransaksi);
        $responseDetail = Http::getData($urlDetail, $headers);
        $resultDetail   = json_decode($responseDetail, true);

        // Cari tepat berdasarkan ID transaksi agar tidak menimpa baris lain jika ada >1 row unpaid
        $d = ORM::for_table('tbl_payment_gateway')->find_one((int) $trx['id']);
        if (!$d) {
            $d = ORM::for_table('tbl_payment_gateway')
                ->where('username', $user['username'])
                ->where('status', 1)
                ->order_by_desc('id')
                ->find_one();
        }

        $d->gateway_trx_id = $idTransaksi;
        $d->pg_url_payment = U . 'plugin/viaqris_show_payment&id=' . $d['id'];
        $d->pg_request     = json_encode($resultDetail);
        $d->expired_date   = date('Y-m-d H:i:s', strtotime($expiry));
        $d->save();
        r2(U . "plugin/viaqris_show_payment&id=" . $d['id'], 's', Lang::T("Create Transaction Success"));
    } else {
        $errorMessage = $result['message'] ?? 'Kesalahan tidak diketahui dari viaQris.';
        viaqris_send_telegram("viQris payment failed\n\n" . json_encode($errorMessage, JSON_PRETTY_PRINT));
        r2(U . 'order/package', 'e', Lang::T("Failed to create transaction."));
    }
}

function viaqris_get_status($trx, $user)
{
    global $config;

    // 1. Cek status aktual di DB sebelum menghubungi API ViaQRIS (hemat request & cegah proses ulang)
    $fresh_trx = ORM::for_table('tbl_payment_gateway')->find_one((int) $trx['id']);
    if ($fresh_trx) {
        $trx = $fresh_trx;
    }
    if ((int) $trx['status'] === 2) {
        r2(U . "order/view/" . $trx['id'], 's', Lang::T("Transaction has been paid."));
    }
    if ((int) $trx['status'] === 3) {
        r2(U . "order/view/" . $trx['id'], 'd', Lang::T("Transaction expired or cancelled."));
    }
    if ((int) $trx['status'] === 4) {
        r2(U . "order/view/" . $trx['id'], 'd', Lang::T("Transaction has been cancelled."));
    }

    $api_url = $config['viaqris_api_url'] . '?id=' . urlencode($trx['gateway_trx_id']);
    $headers = [
        'Content-Type: application/json',
        'X-API-Token: ' . $config['viaqris_api_key']
    ];

    $raw_response = Http::getData($api_url, $headers);
    if ($raw_response === false) {
        viaqris_send_telegram("viaqris payment status failed - HTTP request failed for TRX ID: {$trx['gateway_trx_id']}");
        r2(U . "order/view/" . $trx['id'], 'w', Lang::T("Failed to connect to payment gateway. Please try again."));
    }

    $api_response = json_decode($raw_response, true);
    if (!is_array($api_response) || !isset($api_response['id'])) {
        viaqris_send_telegram("viaqris payment status failed - Invalid API response structure for TRX ID: {$trx['gateway_trx_id']}:\n\n" . $raw_response);
        r2(U . "order/view/" . $trx['id'], 'w', Lang::T("Failed to get transaction status. Invalid API response format."));
    }

    $result                = $api_response;
    $status_pembayaran_api = $result['status_pembayaran_transaksi'] ?? 'Unknown';

    if ($status_pembayaran_api == 'Belum Bayar') {
        r2(U . "order/view/" . $trx['id'], 'w', Lang::T("Transaction still unpaid."));
    } elseif (in_array($status_pembayaran_api, ['Berhasil'], true)) {
        $channel = !empty($result['nama']) ? (string) $result['nama'] : 'QRIS';
        $claim   = viaqris_atomic_claim_and_recharge($trx, $user, $channel, $result);

        if ($claim['result'] === 'success' || $claim['result'] === 'already_paid') {
            r2(U . "order/view/" . $trx['id'], 's', Lang::T("Transaction has been paid."));
        } elseif ($claim['result'] === 'not_unpaid') {
            r2(U . "order/view/" . $trx['id'], 'd', Lang::T("Transaction expired or cancelled."));
        } else {
            viaqris_send_telegram("viaqris payment status - Failed to activate package for user {$user['id']} TRX ID: {$trx['id']}");
            r2(U . "order/view/" . $trx['id'], 'd', Lang::T("Failed to activate your Package, try again later."));
        }
    } elseif (in_array($status_pembayaran_api, ['Dibatalkan', 'Kedaluwarsa'], true)) {
        $db   = ORM::get_db();
        $stmt = $db->prepare('UPDATE tbl_payment_gateway SET pg_paid_response = ?, status = 3 WHERE id = ? AND status = 1');
        $stmt->execute([json_encode($result), (int) $trx['id']]);
        r2(U . "order/view/" . $trx['id'], 'd', Lang::T("Transaction expired or cancelled."));
    } else {
        viaqris_send_telegram("viaqris payment status - Unhandled API status for TRX ID: {$trx['gateway_trx_id']}: {$status_pembayaran_api}\n\n" . json_encode($result, JSON_PRETTY_PRINT));
        r2(U . "order/view/" . $trx['id'], 'w', Lang::T("Transaction status is currently: ") . $status_pembayaran_api);
    }
}

// callback webhook
function viaqris_payment_notification()
{
    global $config;

    $raw_payload = file_get_contents('php://input');
    $payload     = json_decode($raw_payload, true);

    if (!is_array($payload) || !isset($payload['transactionId']) || !isset($payload['status']) || !isset($payload['amount'])) {
        http_response_code(400);
        echo json_encode(['message' => 'Invalid webhook payload. Missing required fields.']);
        error_log("ViaQris Webhook: Invalid payload received. Raw: " . $raw_payload);
        exit();
    }

    $transaction_id_api = trim((string) $payload['transactionId']);
    $status_api         = trim((string) $payload['status']);
    $amount_api         = (float) $payload['amount'];

    if ($status_api === 'Berhasil') {
        $trx = ORM::for_table('tbl_payment_gateway')
            ->where('gateway_trx_id', $transaction_id_api)
            ->order_by_desc('id')
            ->find_one();

        if (!$trx) {
            http_response_code(404);
            echo json_encode(['message' => 'Transaction not found in local database.']);
            error_log("ViaQris Webhook: Transaction ID {$transaction_id_api} not found locally.");
            exit();
        }

        if ((int) $trx['status'] === 2) {
            http_response_code(200);
            echo json_encode(['message' => 'Webhook received, transaction already paid.']);
            exit();
        }

        // Validasi nominal minimal agar webhook palsu / kurang bayar tidak lolos
        $expected_price = (float) $trx['price'];
        if ($amount_api > 0 && $expected_price > 0 && $amount_api < ($expected_price - 1)) {
            viaqris_send_telegram("ViaQris Webhook WARNING: Nominal kurang bayar untuk TRX {$transaction_id_api}. Diterima: {$amount_api}, Tagihan: {$expected_price}");
            http_response_code(400);
            echo json_encode(['message' => 'Paid amount is less than transaction price.']);
            exit();
        }

        $user = ORM::for_table('tbl_customers')->where('username', $trx['username'])->find_one();
        if (!$user) {
            http_response_code(404);
            echo json_encode(['message' => 'User associated with transaction not found.']);
            error_log("ViaQris Webhook: User for TRX ID {$transaction_id_api} not found. Username: {$trx['username']}");
            exit();
        }

        $channel = trim((string) ($payload['senderName'] ?? ($payload['message'] ?? 'QRIS')));
        $claim   = viaqris_atomic_claim_and_recharge($trx, $user, $channel, $payload);

        if ($claim['result'] === 'success') {
            http_response_code(200);
            echo json_encode([
                'message' => 'Webhook received and transaction updated successfully.',
                'invoice' => $claim['invoice']
            ]);
            exit();
        } elseif ($claim['result'] === 'already_paid') {
            http_response_code(200);
            echo json_encode([
                'message' => 'Webhook received, transaction already paid.',
                'invoice' => $claim['invoice']
            ]);
            exit();
        } elseif ($claim['result'] === 'not_unpaid') {
            viaqris_send_telegram(
                "ViaQris Webhook NOTICE: Dana masuk (Berhasil) untuk TRX {$transaction_id_api} (@{$trx['username']}), " .
                "namun status lokal sudah {$claim['status']} (Expired/Dibatalkan). Mohon cek manual."
            );
            http_response_code(200);
            echo json_encode(['message' => 'Webhook acknowledged, transaction is no longer unpaid.']);
            exit();
        } else {
            viaqris_send_telegram("viaqris_payment_notification: Activation FAILED for TRX ID {$transaction_id_api}: \n\n" . json_encode($payload, JSON_PRETTY_PRINT));
            http_response_code(500);
            echo json_encode(['message' => 'Failed to activate user package.']);
            exit();
        }
    } else {
        http_response_code(200);
        echo json_encode(['message' => "Webhook received, status '{$status_api}' not processed for update."]);
        error_log("ViaQris Webhook: Unhandled status '{$status_api}' for TRX ID {$transaction_id_api}.");
        exit();
    }
}

function viaqris_get_server()
{
}
