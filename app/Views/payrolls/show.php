<?php
  $companyPayrollAllowManager = (int)($company['payroll_allow_manager'] ?? ($_SESSION['company_payroll_allow_manager'] ?? 0)) === 1;
  $canManage = \Core\Auth::role() === 'owner'
      || (\Core\Auth::role() === 'manager' && $companyPayrollAllowManager);

  $statusLabel = ($period['status'] ?? '') === 'approved' ? 'Schváleno' : 'Rozpracováno';

  // Podklady pro účetní ze snapshotu schválené výplaty.
  $formatMoneyCompact = static function (float $value): string {
      $decimals = abs($value - round($value)) < 0.005 ? 0 : 2;
      return number_format($value, $decimals, ',', ' ');
  };
  $formatHoursCompact = static function (float $value): string {
      $decimals = abs($value - round($value)) < 0.005 ? 0 : 2;
      return number_format($value, $decimals, ',', ' ');
  };
  $formatDayRanges = static function (array $dates): string {
      if (empty($dates)) return '';
      sort($dates);
      $dates = array_values(array_unique($dates));
      $parts = [];
      $start = $prev = new \DateTimeImmutable($dates[0]);
      $flush = static function (\DateTimeImmutable $a, \DateTimeImmutable $b) use (&$parts): void {
          $parts[] = $a == $b ? $a->format('j') : $a->format('j') . ' - ' . $b->format('j');
      };
      for ($i = 1, $n = count($dates); $i < $n; $i++) {
          $current = new \DateTimeImmutable($dates[$i]);
          if ($prev->modify('+1 day')->format('Y-m-d') === $current->format('Y-m-d')) {
              $prev = $current;
              continue;
          }
          $flush($start, $prev);
          $start = $prev = $current;
      }
      $flush($start, $prev);
      return implode(' a ', $parts);
  };
  $payrollExportRows = [];
  if ($canManage && ($period['status'] ?? '') === 'approved') {
      foreach ($items as $exportItem) {
          $vacationDates = $ocrDates = $sickDates = [];
          $saturdayHours = 0.0;
          foreach (($daysByItem[(int)$exportItem['id']] ?? []) as $exportDay) {
              $type = (string)($exportDay['day_type'] ?? '');
              $date = (string)($exportDay['day_date'] ?? '');
              if ($type === 'vacation') $vacationDates[] = $date;
              if ($type === 'ocr') $ocrDates[] = $date;
              if ($type === 'sick') $sickDates[] = $date;
              if ($date !== '' && (int)(new \DateTimeImmutable($date))->format('N') === 6
                  && in_array($type, ['work', 'weekend_work', 'holiday_work'], true)) {
                  $saturdayHours += (float)($exportDay['hours'] ?? 0);
              }
          }
          $payrollExportRows[] = [
              'name' => (string)$exportItem['user_name_snapshot'],
              'base' => (float)$exportItem['base_salary_amount'],
              'bonuses' => (float)$exportItem['company_bonus_amount']
                  + (float)$exportItem['personal_bonus_amount']
                  + (float)$exportItem['weekend_bonus_amount']
                  + (float)$exportItem['holiday_bonus_amount'],
              'vacation' => $vacationDates,
              'ocr' => $ocrDates,
              'sick' => $sickDates,
              'saturday_hours' => $saturdayHours,
          ];
      }
  }
?>

<style>
.payroll-draft-grid { display: grid; grid-template-columns: minmax(0, 1fr); gap: 1rem; align-items: start; }
@media (min-width: 1440px) { .payroll-draft-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
.payroll-employee { scroll-margin-top: 1rem; }
.payroll-days summary { display: list-item; }
</style>
<div class="space-y-6">
  <div class="rounded-2xl shadow p-6"
       style="background: var(--card); border: 1px solid var(--border);">
    <div class="flex items-start justify-between gap-4">
      <div>
        <h1 class="text-2xl font-semibold" style="color: var(--text);">
          Výplata <?= sprintf('%02d/%04d', (int)$period['month'], (int)$period['year']) ?>
        </h1>
        <p class="text-sm mt-1" style="color: var(--muted);">
          Stav: <?= $statusLabel ?>
          • Docházka: <?= (int)($period['attendance_locked'] ?? 0) === 1 ? 'uzamčena' : 'neuzamčena' ?>
        </p>
      </div>

      <?php if ($canManage): ?>
        <div class="flex gap-2">
          <?php if (($period['status'] ?? '') === 'draft'): ?>
            <form method="POST" action="/payrolls/<?= (int)$period['id'] ?>/approve">
              <?= \Core\CSRF::field() ?>
              <button class="btn-primary px-5 py-3 rounded-lg font-semibold">
                Schválit výplatu
              </button>
            </form>
          <?php else: ?>
            <button type="button" onclick="openPayrollExportModal()"
                    class="btn-primary px-5 py-3 rounded-lg font-semibold">
              Export podkladů pro výplaty
            </button>
            <form method="POST" action="/payrolls/<?= (int)$period['id'] ?>/reopen">
              <?= \Core\CSRF::field() ?>
              <button class="px-5 py-3 rounded-lg font-semibold"
                      style="background: var(--bg); border: 1px solid var(--border); color: var(--text);">
                Znovu otevřít
              </button>
            </form>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <?php if (empty($items)): ?>
    <div class="rounded-2xl shadow p-6"
         style="background: var(--card); border: 1px solid var(--border);">
      <div class="text-sm italic" style="color: var(--muted);">
        Pro tuto výplatu nejsou dostupné žádné položky.
      </div>
    </div>
  <?php else: ?>
    <div class="<?= ($period['status'] ?? '') === 'draft' ? 'payroll-draft-grid' : 'space-y-4' ?>">
      <?php foreach ($items as $item): ?>
        <?php
          $hoursShortfall = (float)$item['credited_hours'] < (float)$item['target_hours'];
        ?>

        <div id="payroll-user-<?= (int)$item['user_id'] ?>" class="rounded-2xl shadow p-4 min-w-0 payroll-employee"
             style="background: var(--card); border: 1px solid var(--border);">
          <div class="flex items-start justify-between gap-4 mb-4">
            <div>
              <h2 class="text-lg font-semibold" style="color: var(--text);">
                <?= htmlspecialchars($item['user_name_snapshot']) ?>
              </h2>
              <p class="text-sm mt-1" style="color: var(--muted);">
                Režim mzdy: <?= htmlspecialchars($item['payroll_salary_mode_snapshot']) ?>
              </p>
            </div>

            <div class="text-right">
              <div class="text-xl font-semibold" style="color: var(--text);">
                <?= number_format((float)$item['gross_total_amount'], 2, ',', ' ') ?> Kč
              </div>
              <div class="text-sm" style="color: var(--muted);">
                Hrubá mzda pro účetní
              </div>
            </div>
          </div>

          <div class="grid grid-cols-2 gap-2 mb-3">
            <div class="rounded-xl p-3" style="background: var(--bg); border: 1px solid var(--border);">
              <div class="text-sm" style="color: var(--muted);">Základní mzda</div>
              <div class="font-semibold mt-1" style="color: var(--text);">
                <?= number_format((float)$item['base_salary_amount'], 2, ',', ' ') ?> Kč
              </div>
            </div>

            <div class="rounded-xl p-3" style="background: var(--bg); border: 1px solid var(--border);">
              <div class="text-sm" style="color: var(--muted);">Firemní prémie</div>
              <div class="font-semibold mt-1" style="color: var(--text);">
                <?= number_format((float)$item['company_bonus_amount'], 2, ',', ' ') ?> Kč
              </div>
            </div>

            <div class="rounded-xl p-3" style="background: var(--bg); border: 1px solid var(--border);">
              <div class="text-sm" style="color: var(--muted);">Příplatek víkend</div>
              <div class="font-semibold mt-1" style="color: var(--text);">
                <?= number_format((float)$item['weekend_bonus_amount'], 2, ',', ' ') ?> Kč
              </div>
            </div>

            <div class="rounded-xl p-3" style="background: var(--bg); border: 1px solid var(--border);">
              <div class="text-sm" style="color: var(--muted);">Příplatek svátek</div>
              <div class="font-semibold mt-1" style="color: var(--text);">
                <?= number_format((float)$item['holiday_bonus_amount'], 2, ',', ' ') ?> Kč
              </div>
            </div>
          </div>

          <div class="grid grid-cols-2 gap-2 mb-3">
            <div class="rounded-xl p-3" style="background: var(--bg); border: 1px solid var(--border);">
              <div class="text-sm" style="color: var(--muted);">Dotační hodiny</div>
              <div class="font-semibold mt-1" style="color: var(--text);">
                <?= number_format((float)$item['target_hours'], 2, ',', ' ') ?> hod.
              </div>
            </div>

            <div class="rounded-xl p-3"
                 style="
                   background: <?= $hoursShortfall ? 'var(--notification-error-bg, #fee2e2)' : 'var(--bg)' ?>;
                   border: 1px solid <?= $hoursShortfall ? 'var(--notification-error-border, #fecaca)' : 'var(--border)' ?>;
                 ">
              <div class="text-sm" style="color: <?= $hoursShortfall ? 'var(--notification-error-text, #991b1b)' : 'var(--muted)' ?>;">
                Uznané hodiny
              </div>
              <div class="font-semibold mt-1" style="color: <?= $hoursShortfall ? 'var(--notification-error-text, #991b1b)' : 'var(--text)' ?>;">
                <?= number_format((float)$item['credited_hours'], 2, ',', ' ') ?> hod.
              </div>
              <?php if ($hoursShortfall): ?>
                <div class="text-xs mt-2" style="color: var(--notification-error-text, #991b1b);">
                  Nesplněna měsíční dotace hodin.
                </div>
              <?php endif; ?>
            </div>

            <div class="rounded-xl p-3" style="background: var(--bg); border: 1px solid var(--border);">
              <div class="text-sm" style="color: var(--muted);">Víkendy / svátky</div>
              <div class="font-semibold mt-1" style="color: var(--text);">
                <?= number_format((float)$item['weekend_hours'], 2, ',', ' ') ?> / <?= number_format((float)$item['holiday_hours'], 2, ',', ' ') ?> hod.
              </div>
            </div>

            <div class="rounded-xl p-3" style="background: var(--bg); border: 1px solid var(--border);">
              <div class="text-sm" style="color: var(--muted);">Dovolená / OČR / PN</div>
              <div class="font-semibold mt-1" style="color: var(--text);">
                <?= number_format((float)$item['vacation_hours'], 2, ',', ' ') ?> /
                <?= number_format((float)$item['ocr_hours'], 2, ',', ' ') ?> /
                <?= number_format((float)$item['sick_hours'], 2, ',', ' ') ?> hod.
              </div>
            </div>
          </div>

          <?php if ($canManage && ($period['status'] ?? '') === 'draft'): ?>
            <form method="POST" action="/payrolls/<?= (int)$period['id'] ?>/update-item" class="space-y-2 mb-3">
              <?= \Core\CSRF::field() ?>
              <input type="hidden" name="item_id" value="<?= (int)$item['id'] ?>">

              <div class="grid md:grid-cols-2 gap-2">
                <div>
                  <label class="text-sm" style="color: var(--text);">Osobní ohodnocení<?php if (isset($previousPersonalBonuses[(int)$item['user_id']])): ?> (minule: <?= number_format($previousPersonalBonuses[(int)$item['user_id']], 2, ',', ' ') ?> Kč)<?php endif; ?></label>
                  <input type="text"
                         name="personal_bonus_amount"
                         value="<?= htmlspecialchars((string)$item['personal_bonus_amount']) ?>"
                         class="mt-1 w-full px-3 py-2 rounded-lg"
                         style="background: var(--bg); border: 1px solid var(--border); color: var(--text);">
                </div>

                <div>
                  <label class="text-sm" style="color: var(--text);">Poznámka</label>
                  <input type="text"
                         name="note"
                         value="<?= htmlspecialchars((string)($item['note'] ?? '')) ?>"
                         class="mt-1 w-full px-3 py-2 rounded-lg"
                         style="background: var(--bg); border: 1px solid var(--border); color: var(--text);">
                </div>
              </div>

              <button class="btn-primary px-4 py-2 rounded-lg font-semibold">
                Uložit úpravy zaměstnance
              </button>
            </form>

            <div class="flex flex-wrap gap-2 mb-5">
              <form method="POST" action="/payrolls/<?= (int)$period['id'] ?>/allow-attendance-edit">
                <?= \Core\CSRF::field() ?>
                <input type="hidden" name="item_id" value="<?= (int)$item['id'] ?>">
                <button class="px-4 py-2 rounded-lg font-semibold"
                        style="background: var(--bg); border: 1px solid var(--border); color: var(--text);">
                  Otevřít docházku k úpravě
                </button>
              </form>

              <form method="POST" action="/payrolls/<?= (int)$period['id'] ?>/recalculate-item">
                <?= \Core\CSRF::field() ?>
                <input type="hidden" name="item_id" value="<?= (int)$item['id'] ?>">
                <button class="px-4 py-2 rounded-lg font-semibold"
                        style="background: var(--bg); border: 1px solid var(--border); color: var(--text);">
                  Přepočítat z docházky
                </button>
              </form>
            </div>
          <?php elseif ((float)$item['personal_bonus_amount'] > 0 || !empty($item['note'])): ?>
            <div class="mb-5 rounded-xl p-3" style="background: var(--bg); border: 1px solid var(--border);">
              <div class="text-sm" style="color: var(--muted);">Osobní ohodnocení</div>
              <div class="font-semibold mt-1" style="color: var(--text);">
                <?= number_format((float)$item['personal_bonus_amount'], 2, ',', ' ') ?> Kč
              </div>

              <?php if (!empty($item['note'])): ?>
                <div class="text-sm mt-3" style="color: var(--muted);">
                  Poznámka: <?= htmlspecialchars((string)$item['note']) ?>
                </div>
              <?php endif; ?>
            </div>
          <?php endif; ?>

          <details class="rounded-xl p-3 payroll-days" <?= ($period['status'] ?? '') === 'draft' ? '' : 'open' ?> style="background: var(--bg); border: 1px solid var(--border);">
            <summary class="font-semibold cursor-pointer" style="color: var(--text);">Rozpis dní</summary>
            <div class="mt-3">

            <?php $days = $daysByItem[(int)$item['id']] ?? []; ?>
            <?php if (empty($days)): ?>
              <div class="text-sm italic" style="color: var(--muted);">Bez rozpadu dní.</div>
            <?php else: ?>
              <div class="space-y-2">
                <?php foreach ($days as $day): ?>
                  <div class="flex items-center justify-between gap-4 text-sm" style="color: var(--text);">
                    <div>
                      <?= htmlspecialchars((string)$day['day_date']) ?>
                      <span style="color: var(--muted);">• <?= htmlspecialchars((string)$day['label']) ?></span>
                    </div>
                    <div><?= number_format((float)$day['hours'], 2, ',', ' ') ?> hod.</div>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
            </div>
          </details>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>


<?php if ($canManage && ($period['status'] ?? '') === 'approved'): ?>
<div id="payrollExportModal" class="fixed inset-0 z-50 hidden items-center justify-center p-4"
     style="background: rgba(0,0,0,.55);" onclick="if(event.target===this) closePayrollExportModal()">
  <div class="w-full max-w-5xl max-h-[85vh] overflow-hidden rounded-2xl shadow-2xl flex flex-col"
       style="background: var(--card); border: 1px solid var(--border);">
    <div class="flex items-center justify-between gap-4 p-5 border-b" style="border-color: var(--border);">
      <div>
        <h2 class="text-xl font-semibold" style="color: var(--text);">Podklady pro výplaty</h2>
        <p class="text-sm mt-1" style="color: var(--muted);">
          <?= sprintf('%02d/%04d', (int)$period['month'], (int)$period['year']) ?> · schválená výplata
        </p>
      </div>
      <button type="button" onclick="closePayrollExportModal()" class="text-2xl leading-none px-2" style="color: var(--muted);" aria-label="Zavřít">×</button>
    </div>

    <div class="p-5 overflow-y-auto space-y-3">
      <?php foreach ($payrollExportRows as $row): ?>
        <?php
          $vacationRange = $formatDayRanges($row['vacation']);
          $ocrRange = $formatDayRanges($row['ocr']);
          $sickRange = $formatDayRanges($row['sick']);
        ?>
        <div class="rounded-xl p-4 text-sm md:text-base leading-relaxed"
             style="background: var(--bg); border: 1px solid var(--border); color: var(--text);">
          <strong><?= htmlspecialchars($row['name']) ?></strong>
          – základ: <?= $formatMoneyCompact($row['base']) ?> Kč;
          prémie: <?= $formatMoneyCompact($row['bonuses']) ?> Kč;
          Dovolené: <?= count($row['vacation']) ?> (<?= htmlspecialchars($vacationRange) ?>);
          OČR: <?= count($row['ocr']) ?> (<?= htmlspecialchars($ocrRange) ?>);
          PN: <?= count($row['sick']) ?> (<?= htmlspecialchars($sickRange) ?>);
          Soboty: <?= $formatHoursCompact($row['saturday_hours']) ?> h.
        </div>
      <?php endforeach; ?>
    </div>

    <div class="flex justify-end p-5 border-t" style="border-color: var(--border);">
      <button type="button" onclick="closePayrollExportModal()" class="btn-primary px-5 py-3 rounded-lg font-semibold">Zavřít</button>
    </div>
  </div>
</div>
<script>
function openPayrollExportModal() {
  const modal = document.getElementById('payrollExportModal');
  if (!modal) return;
  modal.classList.remove('hidden');
  modal.classList.add('flex');
  document.body.style.overflow = 'hidden';
}
function closePayrollExportModal() {
  const modal = document.getElementById('payrollExportModal');
  if (!modal) return;
  modal.classList.add('hidden');
  modal.classList.remove('flex');
  document.body.style.overflow = '';
}
document.addEventListener('keydown', function (event) {
  if (event.key === 'Escape') closePayrollExportModal();
});
</script>
<?php endif; ?>
