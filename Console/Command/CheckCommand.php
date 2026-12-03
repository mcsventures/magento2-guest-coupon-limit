<?php
declare(strict_types=1);

namespace Mconnect\GuestCouponLimit\Console\Command;

use Magento\Framework\Console\Cli;
use Mconnect\GuestCouponLimit\Model\Identity;
use Mconnect\GuestCouponLimit\Model\LimitChecker;
use Mconnect\GuestCouponLimit\Model\ResourceModel\Usage as UsageResource;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Command\Command;

/**
 * bin/magento mconnect:guest-coupon-limit:check <email> (--rule=ID | --coupon=CODE)
 *     [--street=... --postcode=... --country=US] [--store=1]
 *
 * Read-only. Shows how many earlier orders count for this email (and address) against the rule's Uses per Customer,
 * using the store's settings.
 */
class CheckCommand extends Command
{
    /** @var LimitChecker */
    private $checker;

    /** @var UsageResource */
    private $usage;

    /** @var Identity */
    private $identity;

    public function __construct(
        LimitChecker $checker,
        UsageResource $usage,
        Identity $identity,
        ?string $name = null
    ) {
        $this->checker = $checker;
        $this->usage = $usage;
        $this->identity = $identity;
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName('mconnect:guest-coupon-limit:check')
            ->setDescription('Show how many earlier orders count against a coupon rule for an email address.')
            ->addArgument('email', InputArgument::REQUIRED, 'Guest email address')
            ->addOption('rule', null, InputOption::VALUE_REQUIRED, 'Cart price rule ID')
            ->addOption('coupon', null, InputOption::VALUE_REQUIRED, 'Coupon code (used to find the rule)')
            ->addOption('street', null, InputOption::VALUE_REQUIRED, 'Shipping street', '')
            ->addOption('postcode', null, InputOption::VALUE_REQUIRED, 'Shipping postcode', '')
            ->addOption('country', null, InputOption::VALUE_REQUIRED, 'Shipping country code, e.g. US', '')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view ID whose settings to use', '1');
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $email = (string)$input->getArgument('email');
        $ruleId = (int)$input->getOption('rule');
        $coupon = trim((string)$input->getOption('coupon'));
        if ($ruleId <= 0 && $coupon !== '') {
            $ruleId = (int)$this->usage->getRuleIdByCouponCode($coupon);
            if ($ruleId <= 0) {
                $output->writeln('<error>No coupon with code "' . $coupon . '".</error>');
                return Cli::RETURN_FAILURE;
            }
        }
        if ($ruleId <= 0) {
            $output->writeln('<error>Give --rule=ID or --coupon=CODE.</error>');
            return Cli::RETURN_FAILURE;
        }
        $rules = $this->usage->getCouponRules([$ruleId]);
        if (!isset($rules[$ruleId])) {
            $output->writeln('<error>Rule ' . $ruleId . ' does not exist or does not use a coupon.</error>');
            return Cli::RETURN_FAILURE;
        }
        $limit = (int)$rules[$ruleId];
        $storeId = (int)$input->getOption('store');
        $addressHash = $this->identity->addressHash(
            (string)$input->getOption('street'),
            (string)$input->getOption('postcode'),
            strtoupper((string)$input->getOption('country'))
        );
        $count = $this->checker->getUsedCount($ruleId, $email, $addressHash, $storeId);

        $output->writeln('Rule ID: ' . $ruleId);
        $output->writeln('Uses per Customer: ' . ($limit > 0 ? (string)$limit : '0 (no limit, the module does not check this rule)'));
        $output->writeln('Normalized email: ' . $this->identity->normalizeEmail($email));
        $output->writeln('Address used: ' . ($addressHash !== null ? 'yes' : 'no'));
        $output->writeln('Earlier orders that count: ' . $count);
        if ($limit > 0) {
            $output->writeln($count >= $limit
                ? '<comment>Limit reached: a guest with this email would be refused when the module is enabled.</comment>'
                : '<info>Limit not reached.</info>');
        }
        $output->writeln('Rows in mconnect_guest_coupon_usage: ' . $this->usage->countRows());
        return Cli::RETURN_SUCCESS;
    }
}
