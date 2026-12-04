<?php

declare(strict_types=1);

namespace Wallee\Payment\Model\Webhook\Transaction;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResourceModel;
use Wallee\Payment\Api\TransactionInfoRepositoryInterface;
use Wallee\Payment\Model\Webhook\OrderInvoiceTrait;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Transaction\State as CoreTransactionState;
use Wallee\PluginCore\Webhook\Command\WebhookCommand;
use Wallee\PluginCore\Webhook\Enum\LifecycleAction;
use Wallee\PluginCore\Webhook\TransactionActionResolver;
use Wallee\PluginCore\Webhook\WebhookContext;

/**
 * Handles declined transactions, e.g. an unpaid prepayment the portal declines after its due date.
 */
class DeclineCommand extends WebhookCommand
{
    use OrderInvoiceTrait;
    use TransactionCommandTrait;

    /**
     *
     * @param WebhookContext $context
     * @param LoggerInterface $logger
     * @param OrderRepositoryInterface $orderRepository
     * @param TransactionInfoRepositoryInterface $transactionInfoRepository
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param OrderResourceModel $orderResourceModel
     * @param OrderFactory $orderFactory
     * @param TransactionActionResolver $transactionActionResolver
     */
    public function __construct(
        WebhookContext $context,
        LoggerInterface $logger,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly TransactionInfoRepositoryInterface $transactionInfoRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly OrderResourceModel $orderResourceModel,
        private readonly OrderFactory $orderFactory,
        private readonly TransactionActionResolver $transactionActionResolver
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * Execute decline command for the current webhook context.
     *
     * @return mixed
     */
    public function execute(): mixed
    {
        $this->logger->info(sprintf('Running DeclineCommand for entity ID: %d', $this->context->entityId));

        $order = $this->findOrder();
        if (!$order) {
            $this->logger->warning(
                sprintf(
                    'DeclineCommand: No order found for entity ID: %d',
                    $this->context->entityId
                )
            );
            return null;
        }

        $remoteState = CoreTransactionState::tryFrom($this->context->remoteState);
        $action = $remoteState !== null ? $this->transactionActionResolver->resolve($remoteState) : null;

        if ($action !== LifecycleAction::CANCEL_ORDER) {
            $this->logger->warning(sprintf(
                'DeclineCommand: Resolved action %s does not imply cancellation; skipping order %s.',
                $action !== null ? $action->name : 'UNKNOWN',
                $order->getIncrementId()
            ));
            return null;
        }

        // Work on the order as the database currently holds it, not on the snapshot the
        // repository cached before the order lock was taken.
        $order = $this->reloadOrder($order);

        if ($order->getState() === Order::STATE_COMPLETE || $order->getState() === Order::STATE_CLOSED) {
            $this->logger->debug('DeclineCommand: Skipping. Order is already Complete/Closed.');
            return null;
        }

        $transactionInfo = $this->findTransactionInfo();
        if (!$transactionInfo) {
            $this->logger->warning(
                sprintf(
                    'DeclineCommand: No TransactionInfo found for entity ID: %d',
                    $this->context->entityId
                )
            );
            return null;
        }

        $spaceId = (int) $transactionInfo->getSpaceId();
        $sdkTransactionId = $this->context->entityId;

        $invoice = $this->getInvoiceForTransaction($sdkTransactionId, $spaceId, $order);

        if ($invoice && $invoice->canCancel()) {
            $order->setWalleeInvoiceAllowManipulation(true);
            $invoice->cancel();
            $order->addRelatedObject($invoice);
            $this->logger->info("DeclineCommand: Canceled invoice {$invoice->getIncrementId()}.");
        }

        if ($order->canCancel()) {
            $this->logger->info(sprintf('DeclineCommand: Canceling order %s.', $order->getIncrementId()));
            $order->registerCancellation($this->getCancellationComment($order, $spaceId, $sdkTransactionId), false);
        } else {
            $this->logger->debug(sprintf(
                'DeclineCommand: Skipping cancellation. Order %s state is %s.',
                $order->getIncrementId(),
                $order->getState()
            ));
        }

        $this->orderRepository->save($order);

        $this->logger->info('DeclineCommand: Completed.', [
            'orderId' => $order->getIncrementId(),
            'state' => $order->getState(),
        ]);

        return $order;
    }

    /**
     * Builds the order history comment the 2.x DeclineCommand wrote on cancellation.
     *
     * @param Order $order
     * @param int $spaceId
     * @param int $transactionId
     * @return string
     */
    private function getCancellationComment(Order $order, int $spaceId, int $transactionId): string
    {
        /** @var \Magento\Sales\Model\Order\Payment $payment */
        $payment = $order->getPayment();
        $message = $payment->prependMessage(\__('Registered update about denied payment.'));

        return $message . ' ' . \__('Transaction ID: "%1"', $spaceId . '_' . $transactionId);
    }
}
