<?php

namespace App\Console\Commands\Cron;

use App\Models\BankAccount;
use App\Models\BankMutation;
use App\Services\Payment\DepositCompletionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Port cronjob/Mutation.php::mymutasi() + cekmutasi() dalam satu
 * command, mengikuti urutan CI (mymutasi dulu, lalu cekmutasi):
 *
 * mymutasi: untuk tiap bank_account payment_gateway='cekmutasi',
 * GET https://flazpay.id/qris/gomut; tiap item CREDIT dengan amount>0
 * & order_id terisi diinsert sebagai bank_mutation (type bank, name
 * 'Gopay', reference=order_id, payment_gateway 'cekmutasi',
 * created_at dari order_timestamp bila valid) bila belum ada baris
 * ber-reference+gateway sama.
 *
 * cekmutasi: untuk tiap bank_account payment_gateway='cekmutasi',
 * POST form ke https://api.cekmutasi.co.id/v1/bank/search dengan
 * jendela [H-2 00:00:00, hari ini 23:59:59], service_code=nama bank,
 * account_number=username bank, header Api-Key dari website_config
 * 'cekmutasi_token'; tiap item type credit diinsert bila belum ada
 * baris ber-name+amount+description+gateway sama.
 *
 * Command ini HANYA mencatat bank_mutation (tidak mengkredit saldo):
 * penyelesaian deposit dari mutasi tsb dilakukan flaz:cron-deposit-run
 * lewat DepositCompletionService. Panggilan HTTP eksternal berjalan
 * normal (perilaku CI); kegagalan per bank/per item dilog lalu lanjut,
 * exit SUCCESS.
 */
class CronSyncMutationsCommand extends Command
{
    protected $signature = 'flaz:cron-sync-mutations';

    protected $description = 'Sinkron mutasi bank cekmutasi & mymutasi (port cronjob/Mutation::cekmutasi+mymutasi)';

    public function handle(): int
    {
        $this->syncMyMutasi();
        $this->syncCekMutasi();

        return self::SUCCESS;
    }

    private function syncMyMutasi(): void
    {
        $bankAccounts = BankAccount::query()
            ->where('payment_gateway', 'cekmutasi')
            ->get();

        foreach ($bankAccounts as $bank) {
            try {
                $response = Http::timeout(60)
                    ->withHeaders(['Accept' => 'application/json'])
                    ->get('https://flazpay.id/qris/gomut');
            } catch (Throwable $e) {
                $this->error('[MUTATION MYMUTASI] bank '.$bank->name.' gagal: '.$e->getMessage());

                continue;
            }

            if ($response->status() !== 200) {
                $this->error('[MUTATION MYMUTASI] HTTP code error: '.$response->status().' bank '.$bank->name);

                continue;
            }

            $result = $response->json();

            if (! is_array($result)) {
                $this->error('[MUTATION MYMUTASI] JSON decode error bank '.$bank->name);

                continue;
            }

            if (($result['success'] ?? null) !== true
                || ($result['data']['success'] ?? null) !== true) {
                $errorMessage = $result['message']
                    ?? ($result['data']['errors'][0]['message'] ?? 'Unknown error');
                $this->error('[MUTATION MYMUTASI] API error: '.$errorMessage);

                continue;
            }

            $completedGroups = $result['data']['data']['completed'] ?? [];

            if (! is_array($completedGroups) || $completedGroups === []) {
                $this->info('Data mutasi kosong');

                continue;
            }

            foreach ($completedGroups as $group) {
                $items = is_array($group) ? ($group['items'] ?? []) : [];

                if (! is_array($items) || $items === []) {
                    continue;
                }

                foreach ($items as $mutation) {
                    try {
                        $this->insertMyMutasiItem($bank, is_array($mutation) ? $mutation : []);
                    } catch (Throwable $e) {
                        $this->error('[MUTATION MYMUTASI] gagal insert mutasi '.$bank->name.': '.$e->getMessage());

                        continue;
                    }
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $mutation
     */
    private function insertMyMutasiItem($bank, array $mutation): void
    {
        $paymentType = (string) ($mutation['payment_type'] ?? '');
        $orderId = (string) ($mutation['order_id'] ?? '');
        $description = (string) ($mutation['description'] ?? '');
        $amount = (int) ($mutation['amount']['value'] ?? 0);

        if ($paymentType !== 'CREDIT') {
            $this->info('Tipe kredit tidak tersedia');

            return;
        }

        if ($amount <= 0 || $orderId === '') {
            $this->error('[MUTATION MYMUTASI] Data mutasi tidak valid: '.json_encode($mutation));

            return;
        }

        $createdAt = now()->format('Y-m-d H:i:s');

        if (! empty($mutation['order_timestamp'])) {
            $timestamp = strtotime((string) $mutation['order_timestamp']);

            if ($timestamp !== false) {
                $createdAt = date('Y-m-d H:i:s', $timestamp);
            }
        }

        $exists = BankMutation::query()
            ->where('reference', $orderId)
            ->where('payment_gateway', 'cekmutasi')
            ->exists();

        if ($exists) {
            $this->info('Data mutasi sudah tersedia');

            return;
        }

        BankMutation::query()->create([
            'type' => 'bank',
            'name' => 'Gopay',
            'transaction_id' => '',
            'amount' => $amount,
            'description' => $description,
            'reference' => $orderId,
            'payment_gateway' => 'cekmutasi',
            'created_at' => $createdAt,
        ]);

        $this->info('MENAMBAH DATA MUTASI '.strtoupper((string) $bank->name).' BERHASIL | Order ID: '.$orderId.' | Jumlah: '.$amount);
    }

    private function syncCekMutasi(): void
    {
        $bankAccounts = BankAccount::query()
            ->where('payment_gateway', 'cekmutasi')
            ->get();

        $token = DepositCompletionService::websiteConfigValue('cekmutasi_token') ?? '';

        if ($token === '') {
            $this->error('[MUTATION CEKMUTASI] website_config cekmutasi_token kosong; sync dilewati');

            return;
        }

        $from = date('Y-m-d', strtotime('-2 days')).' 00:00:00';
        $to = date('Y-m-d').' 23:59:59';

        foreach ($bankAccounts as $bank) {
            $data = [
                'search' => [
                    'date' => ['from' => $from, 'to' => $to],
                    'service_code' => $bank->name,
                    'account_number' => $bank->username,
                    'amount' => null,
                ],
            ];

            try {
                // CI memakai http_build_query atas array bersarang;
                // Http::asForm menghasilkan encoding yang setara.
                $response = Http::timeout(30)
                    ->withHeaders([
                        'Api-Key' => $token,
                        'Accept' => 'application/json',
                    ])
                    ->asForm()
                    ->post('https://api.cekmutasi.co.id/v1/bank/search', $data);
            } catch (Throwable $e) {
                $this->error('[MUTATION CEKMUTASI] bank '.$bank->name.' gagal: '.$e->getMessage());

                continue;
            }

            $result = $response->json();

            if (! is_array($result)) {
                $this->error('[MUTATION CEKMUTASI] respons bukan JSON valid bank '.$bank->name);

                continue;
            }

            if (($result['success'] ?? null) === false) {
                $errorMessage = $result['error_message'] ?? 'Unknown error';
                $this->error('[MUTATION CEKMUTASI] API error untuk '.$bank->name.': '.$errorMessage);

                continue;
            }

            $mutations = $result['response'] ?? [];

            if (! is_array($mutations)) {
                continue;
            }

            foreach ($mutations as $mutation) {
                if (! is_array($mutation)) {
                    continue;
                }

                try {
                    $this->insertCekMutasiItem($bank, $mutation);
                } catch (Throwable $e) {
                    $this->error('[MUTATION CEKMUTASI] gagal insert mutasi '.$bank->name.': '.$e->getMessage());

                    continue;
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $mutation
     */
    private function insertCekMutasiItem($bank, array $mutation): void
    {
        if (($mutation['type'] ?? null) !== 'credit') {
            $this->info('Tipe kredit tidak tersedia');

            return;
        }

        $amount = (int) str_replace('.00', '', (string) ($mutation['amount'] ?? '0'));
        $description = (string) ($mutation['description'] ?? '');

        $exists = BankMutation::query()
            ->where('name', $bank->name)
            ->where('amount', $amount)
            ->where('description', $description)
            ->where('payment_gateway', 'cekmutasi')
            ->exists();

        if ($exists) {
            $this->info('Data mutasi sudah tersedia');

            return;
        }

        BankMutation::query()->create([
            'type' => 'bank',
            'name' => $bank->name,
            'transaction_id' => '',
            'amount' => $amount,
            'description' => $description,
            'payment_gateway' => 'cekmutasi',
            'created_at' => now()->format('Y-m-d H:i:s'),
        ]);

        $this->info('MENAMBAH DATA MUTASI '.strtoupper((string) $bank->name).' BERHASIL | Jumlah: '.$amount.' | Deskripsi: '.$description);
    }
}
