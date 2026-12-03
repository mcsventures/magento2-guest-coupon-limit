<?php
declare(strict_types=1);

namespace Mconnect\GuestCouponLimit\Console\Command;

use Magento\Framework\Console\Cli;
use Mconnect\GuestCouponLimit\Model\UsageRecorder;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento mconnect:guest-coupon-limit:backfill [--days=365] [--batch=1000]
 *
 * Reads existing orders that used a coupon rule and writes them to mconnect_guest_coupon_usage.
 * Safe to run more than once: rows are unique per order and rule.
 */
class BackfillCommand extends Command
{
    private const OPTION_DAYS = 'days';
    private const OPTION_BATCH = 'batch';

    /** @var UsageRecorder */
    private $recorder;

    public function __construct(UsageRecorder $recorder, ?string $name = null)
    {
        $this->recorder = $recorder;
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName('mconnect:guest-coupon-limit:backfill')
            ->setDescription('Record coupon rule use from existing orders so the guest limit counts them.')
            ->addOption(self::OPTION_DAYS, null, InputOption::VALUE_REQUIRED, 'How many days of orders to read', '365')
            ->addOption(self::OPTION_BATCH, null, InputOption::VALUE_REQUIRED, 'Orders per batch', '1000');
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = (int)$input->getOption(self::OPTION_DAYS);
        $batch = (int)$input->getOption(self::OPTION_BATCH);
        if ($days <= 0 || $batch <= 0 || $batch > 10000) {
            $output->writeln('<error>--days must be above 0 and --batch between 1 and 10000.</error>');
            return Cli::RETURN_FAILURE;
        }
        $sinceUtc = gmdate('Y-m-d H:i:s', time() - $days * 86400);
        $lastId = 0;
        $scanned = 0;
        $written = 0;
        $ruleCache = [];
        try {
            while (true) {
                list($count, $rows, $lastId) = $this->recorder->backfillBatch($lastId, $sinceUtc, $batch, $ruleCache);
                if ($count === 0) {
                    break;
                }
                $scanned += $count;
                $written += $rows;
                $output->writeln(sprintf('Read %d orders with cart rules, last order ID %d', $scanned, $lastId));
                if ($count < $batch) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            $output->writeln('<error>Backfill stopped: ' . $e->getMessage() . '</error>');
            return Cli::RETURN_FAILURE;
        }
        $output->writeln(sprintf(
            '<info>Done. Orders read: %d. Rows written or updated: %d (an updated row counts as 2).</info>',
            $scanned,
            $written
        ));
        return Cli::RETURN_SUCCESS;
    }
}
