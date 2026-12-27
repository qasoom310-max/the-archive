<?php

declare(strict_types=1);

namespace Modules\Rental\Support;

use Carbon\Carbon;
use Modules\Rental\Models\RentalOrder;

/**
 * The order's details for the yellow "Order done successfully" bar on the
 * orders list: who, which car, when it is collected and returned, and where it
 * is delivered or collected. The office forwards it to the customer, so the
 * same rule as the limousine bar applies: no money, phone numbers or notes.
 * Empty fields are dropped.
 */
final class OrderConfirmation
{
    /**
     * The order's own "done" line, one per order (the bar can name several).
     */
    public static function message(RentalOrder $order, bool $isNew): string
    {
        $ref = trim((string) ($order->reference ?? ''));

        if ($ref === '') {
            return $isNew ? (string) __('Order done successfully.') : (string) __('Order has been updated successfully.');
        }

        return $isNew
            ? (string) __('Order done successfully. Ref. # :ref', ['ref' => $ref])
            : (string) __('Order has been updated successfully. Ref. # :ref', ['ref' => $ref]);
    }

    /**
     * @return list<string>
     */
    public static function lines(RentalOrder $order): array
    {
        $lines = [];

        $customer = trim((string) ($order->customer->name ?? ''));
        if ($customer !== '') {
            $lines[] = __('Customer') . ': ' . $customer;
        }

        $car = self::car($order);
        $lines[] = __('Car') . ': ' . ($car !== '' ? $car : __('Not chosen yet'));

        if ($order->start_date instanceof Carbon) {
            $time = trim((string) ($order->hired_time ?? ''));
            $lines[] = __('Pick-up') . ': ' . $order->start_date->isoFormat('DD-MMM-YY') . ($time !== '' ? ' · ' . $time : '');
        }
        if ($order->end_date instanceof Carbon) {
            $time = trim((string) ($order->getAttribute('return_time') ?? ''));
            $lines[] = __('Return') . ': ' . $order->end_date->isoFormat('DD-MMM-YY') . ($time !== '' ? ' · ' . $time : '');
        }
        $returnPlace = trim((string) ($order->getAttribute('return_location') ?? ''));
        if ($returnPlace !== '') {
            $lines[] = __('Return location') . ': ' . $returnPlace;
        }
        $days = $order->durationDays();
        if ($days > 0) {
            $lines[] = __('Rental period') . ': ' . trans_choice(':count day|:count days', $days, ['count' => $days]);
        }

        $place = trim((string) ($order->delivery_location ?? ''));
        if ($place !== '' && (bool) $order->delivery) {
            $lines[] = __('Car delivered to') . ': ' . $place;
        }
        if ($place !== '' && (bool) $order->pickup) {
            $lines[] = __('Car collected from') . ': ' . $place;
        }

        $extra = trim((string) ($order->additional_driver ?? ''));
        if ($extra !== '') {
            $lines[] = __('Additional driver') . ': ' . $extra;
        }

        return $lines;
    }

    /** "Ford Ecosport (White)": the model the customer gets, never the plate. */
    private static function car(RentalOrder $order): string
    {
        $vehicle = $order->vehicle;
        if ($vehicle === null) {
            return '';
        }

        $model = trim(trim((string) ($vehicle->make ?? '')) . ' ' . trim((string) ($vehicle->model ?? '')));
        if ($model === '') {
            $model = trim((string) $vehicle->name);
        }
        $colour = trim((string) ($vehicle->color ?? ''));

        return $model . ($colour !== '' && $model !== '' ? ' (' . $colour . ')' : '');
    }
}
