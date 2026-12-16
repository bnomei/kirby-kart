<?php
use Bnomei\Kart\Kart;
use Bnomei\Kart\OrderLine;

/** @var OrderPage $order */ ?>
<main>
    <h1>Your Order: <a href="<?= $order->urlWithSignature() ?>" style="text-decoration: none"><code><?= $order->title() ?></code></a></h1>

    <table>
        <tr>
            <td>Customer</td>
            <td><?= $order->customer()->toUser()?->email() ?></td>
        </tr>
        <tr>
            <td>Invoice Number</td>
            <td>#<?= esc($order->invoiceNumber()) ?></td>
        </tr>
        <tr>
            <td>Order Date</td>
            <td><?= Kart::formatDate($order->paidDate()) ?></td>
        </tr>
        <tr>
            <td>Order Status</td>
            <td><?= $order->paymentComplete()->toBool() ? 'paid' : 'open' ?></td>
        </tr>
        <tr>
            <td>Order Total</td>
            <td><?= $order->formattedTotal() ?></td>
        </tr>
    </table>

    <table>
        <?php /** @var ProductPage|null $product */
        /** @var OrderLine $line */
        foreach ($order->orderLines() as $line) {
            $product = $line->product();
            ?>
            <tr>
                <td><img src="<?= $product?->gallery()->toFile()?->resize(128)->url() ?>" alt=""></td>
                <td><?= $product?->title() ?></td>
                <td><?= $line->quantity() ?>x</td>
                <td><?= $line->formattedPrice() ?></td>
                <td><?= $line->formattedTotal() ?></td>
            </tr>
        <?php } ?>
    </table>
</main>
