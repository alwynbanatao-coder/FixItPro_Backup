<?php
$quotationBookingData = is_array($quotationBooking ?? null) ? $quotationBooking : [];
$quotationScheduleData = is_array($quotationSchedule ?? null) ? $quotationSchedule : [];
$quotationData = is_array($quotation ?? null) ? $quotation : [];
$quotationServicesData = is_array($quotationData['services'] ?? null) ? $quotationData['services'] : [];
$quotationItemsData = is_array($quotationData['items'] ?? null) ? $quotationData['items'] : [];
$quotationCatalogData = is_array($quotationCatalogPrices ?? null) ? $quotationCatalogPrices : [];
$quotationDays = max((int)($quotationBookingData['total_days'] ?? 0), count($quotationScheduleData['sessions'] ?? []));
if ($quotationDays <= 1) {
    return;
}

$quotationLaborItems = [];
$quotationMaterialItems = [];
foreach ($quotationItemsData as $quotationItem) {
    if (($quotationItem['item_type'] ?? '') === 'labor') {
        $quotationLaborItems[(int)($quotationItem['service_id'] ?? 0)] = $quotationItem;
    } elseif (($quotationItem['item_type'] ?? '') === 'material') {
        $quotationMaterialItems[] = $quotationItem;
    }
}
$quotationPlan = [
    'multi_day_material_staging' => $quotationData['multi_day_material_staging'] ?? null,
    'multi_day_material_note' => $quotationData['multi_day_material_note'] ?? null,
    'multi_day_milestones_json' => $quotationData['multi_day_milestones_json'] ?? null,
    'multi_day_storage_note' => $quotationData['multi_day_storage_note'] ?? null,
];
$quotationMilestones = [];
if (is_string($quotationPlan['multi_day_milestones_json']) && $quotationPlan['multi_day_milestones_json'] !== '') {
    $decodedMilestones = json_decode($quotationPlan['multi_day_milestones_json'], true);
    if (is_array($decodedMilestones)) {
        $quotationMilestones = $decodedMilestones;
    }
}
$stagingLabels = [
    'none' => 'No worker-supplied materials are included.',
    'day1_upfront' => 'Worker-supplied materials are planned for Day 1 delivery.',
    'phased' => 'Worker-supplied materials are planned for phased delivery across the scheduled days.',
];

$scheduleBooking = $quotationBookingData;
$bookingSchedule = $quotationScheduleData;
include __DIR__ . '/multiday_schedule.php';
?>
<section class="multiday-quotation-context" aria-label="Multi-day quotation project plan">
  <h4>Per-Service Labor Breakdown</h4>
  <?php if ($quotationServicesData): ?>
    <div class="booking-schedule-table-wrap">
      <table class="booking-schedule-table multiday-quotation-labor">
        <caption class="sr-only">Catalog labor range and quoted labor amount for each requested service</caption>
        <thead><tr><th scope="col">Requested service</th><th scope="col">Approved catalog range</th><th scope="col">Quoted labor</th></tr></thead>
        <tbody>
          <?php foreach ($quotationServicesData as $quotationService):
            $serviceId = (int)($quotationService['service_id'] ?? 0);
            $catalogPrice = $quotationCatalogData[$serviceId] ?? [];
            $laborItem = $quotationLaborItems[$serviceId] ?? null;
            $rangeLower = $catalogPrice['reference_price_lower'] ?? null;
            $rangeUpper = $catalogPrice['reference_price_upper'] ?? null;
            $unitLabel = (string)($quotationService['quantity_unit'] ?? $catalogPrice['reference_price_unit'] ?? 'unit');
          ?>
          <tr>
            <th scope="row"><?= e((string)($quotationService['service_name_snapshot'] ?? 'Requested service')) ?></th>
            <td><?= is_numeric($rangeLower) && is_numeric($rangeUpper)
                ? '₱' . number_format((float)$rangeLower, 2) . '–₱' . number_format((float)$rangeUpper, 2) . ' / ' . e($unitLabel)
                : 'Approved range unavailable' ?></td>
            <td>
              <?php if ($laborItem): ?>
                <strong>₱<?= number_format((float)($laborItem['line_amount'] ?? 0), 2) ?></strong>
                <?php if (($laborItem['pricing_method'] ?? null) === 'unit_based'): ?>
                  <small class="multiday-quotation-labor__method">₱<?= number_format((float)$laborItem['unit_amount'], 2) ?> / <?= e($unitLabel) ?> × <?= e((string)$laborItem['quantity']) ?></small>
                <?php else: ?>
                  <small class="multiday-quotation-labor__method">Fixed per-service labor</small>
                <?php endif; ?>
              <?php else: ?>
                Labor amount unavailable
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php else: ?>
    <p class="booking-schedule-unavailable">Requested service details are not available in this quotation.</p>
  <?php endif; ?>
  <p class="multiday-quotation-visits-note">The per-service labor total covers all <?= $quotationDays ?> scheduled site visits. Labor remains priced and validated per requested service; no hourly or daily multiplier is added.</p>

  <div class="multiday-quotation-plan">
    <h4>Materials Staging and Delivery</h4>
    <p><strong><?= e($stagingLabels[(string)$quotationPlan['multi_day_material_staging']] ?? 'No materials staging plan recorded.') ?></strong></p>
    <?php if (is_string($quotationPlan['multi_day_material_note']) && trim($quotationPlan['multi_day_material_note']) !== ''): ?>
      <p><?= nl2br(e($quotationPlan['multi_day_material_note'])) ?></p>
    <?php endif; ?>
    <?php if ($quotationMaterialItems): ?>
      <ul class="multiday-quotation-materials">
        <?php foreach ($quotationMaterialItems as $quotationItem): ?>
          <li><?= e((string)$quotationItem['description']) ?> · <?= e((string)$quotationItem['quantity']) ?> <?= e((string)($quotationItem['unit_label'] ?? 'unit')) ?> · <?= ($quotationItem['supplied_by'] ?? '') === 'customer' ? 'Customer supplied' : 'Worker supplied' ?></li>
        <?php endforeach; ?>
      </ul>
    <?php else: ?>
      <p>No itemized materials are included in this quotation.</p>
    <?php endif; ?>
  </div>

  <div class="multiday-quotation-plan">
    <h4>Day-by-Day Work Milestones</h4>
    <?php if ($quotationMilestones): ?>
      <ol class="multiday-quotation-milestones">
        <?php foreach (($quotationScheduleData['sessions'] ?? []) as $milestoneIndex => $milestoneSession):
          $dayNumber = (int)($milestoneSession['session_number'] ?? ($milestoneIndex + 1));
          $milestoneText = $quotationMilestones[(string)$dayNumber] ?? $quotationMilestones[$dayNumber] ?? '';
        ?>
          <li><strong>Day <?= $dayNumber ?>:</strong> <?= e((string)$milestoneText) ?></li>
        <?php endforeach; ?>
      </ol>
    <?php else: ?>
      <p class="booking-schedule-unavailable">No day-by-day milestones were recorded in this offer.</p>
    <?php endif; ?>
  </div>

  <div class="multiday-quotation-plan">
    <h4>Between-Day Tool and Material Storage</h4>
    <?php if (is_string($quotationPlan['multi_day_storage_note']) && trim($quotationPlan['multi_day_storage_note']) !== ''): ?>
      <p><?= nl2br(e($quotationPlan['multi_day_storage_note'])) ?></p>
    <?php else: ?>
      <p class="booking-schedule-unavailable">No between-day storage arrangement was recorded in this offer.</p>
    <?php endif; ?>
  </div>
</section>
