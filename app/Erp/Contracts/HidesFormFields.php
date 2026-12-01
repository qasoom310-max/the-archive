<?php

declare(strict_types=1);

namespace App\Erp\Contracts;

/**
 * Implemented by a model whose engine FormView shows some fields only in
 * certain cases. Asked on every render with the form's CURRENT (unsaved)
 * values, so ticking a box can bring a field up straight away.
 *
 * Hiding a field only takes it off the screen: whatever value it holds is
 * kept and saved as it was.
 *
 * Example: a POS product's website description appears only while "Show in
 * the online store" is ticked and the database is connected to a store.
 */
interface HidesFormFields
{
    /**
     * @param array<string, mixed> $form
     */
    public function formFieldVisible(string $field, array $form): bool;
}
