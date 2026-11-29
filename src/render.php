<?php
declare(strict_types=1);

require_once __DIR__ . '/exceptions.php';

/**
 * Shared queries + HTML render functions.
 *
 * The same functions are used by the full pages and by fragment.php, so the
 * auto-refresh swap produces byte-identical markup.
 */

/* ---------------------------------------------------------------- queries */

/** How many Data Log rows one page shows. */
const LOG_PAGE_SIZE = 100;

/**
 * WHERE clause + args shared by the Data Log, its total count and its export,
 * so a filter cannot mean one thing in the list and another in the count.
 *
 * @return array{0:string,1:array}
 */
function log_filter_where(string $type, string $from, string $to, string $status, int $catId, string $q, string $personType = '', string $exception = ''): array
{
    $where = ' WHERE 1';
    $args  = [];
    if ($type !== '')   { $where .= " AND l.type = ?"; $args[] = $type; }
    if ($from !== '')   { $where .= " AND l.logged_at >= ?"; $args[] = $from . ' 00:00:00'; }
    if ($to !== '')     { $where .= " AND l.logged_at <= ?"; $args[] = $to . ' 23:59:59'; }
    if ($status !== '') { $where .= " AND l.verified = ?"; $args[] = (int) $status; }
    if ($catId > 0)     { $where .= " AND l.category_id = ?"; $args[] = $catId; }
    if (in_array($personType, ['personnel', 'visitor', 'contractor'], true)) {
        $where .= " AND l.person_type = ?";
        $args[] = $personType;
    }
    if ($q !== '') {
        $where .= " AND (l.person LIKE ? OR l.item LIKE ? OR l.dept LIKE ?)";
        $like = '%' . $q . '%';
        array_push($args, $like, $like, $like);
    }
    // exception register: open cases, closed ones, or any record that was one
    if ($exception === 'open')        { $where .= " AND l.exception_state = 'open'"; }
    elseif ($exception === 'closed')  { $where .= " AND l.exception_state = 'closed'"; }
    elseif ($exception === 'any')     { $where .= " AND l.exception_state <> 'none'"; }
    return [$where, $args];
}

/** @return array{0:string,1:array} sql + args for the data log */
function log_filter_sql(string $type, string $from, string $to, string $status, int $catId, string $q, string $personType = '', string $exception = ''): array
{
    [$where, $args] = log_filter_where($type, $from, $to, $status, $catId, $q, $personType, $exception);
    $sql = "SELECT l.*, c.name AS category_name,
                   u.name AS recorder, v.name AS verifier
            FROM logs l
            JOIN categories c ON c.id = l.category_id
            LEFT JOIN users u ON u.id = l.user_id
            LEFT JOIN users v ON v.id = l.verified_by" . $where;
    return [$sql, $args];
}

/** Total rows matching the Data Log filters, for the pager. */
function log_count(string $type, string $from, string $to, string $status, int $catId, string $q, string $personType = '', string $exception = ''): int
{
    [$where, $args] = log_filter_where($type, $from, $to, $status, $catId, $q, $personType, $exception);
    $st = db()->prepare("SELECT COUNT(*) FROM logs l JOIN categories c ON c.id = l.category_id" . $where);
    $st->execute($args);
    return (int) $st->fetchColumn();
}

/**
 * One page of the Data Log, with its total and the page actually shown, so the
 * full page and the live fragment cannot disagree about what "page 2" means.
 *
 * @return array{0:array,1:int,2:int,3:int} rows, total, page, pages
 */
function fetch_log_page(string $type, string $from, string $to, string $status, int $catId, string $q, string $personType = '', string $exception = '', int $page = 1): array
{
    $total = log_count($type, $from, $to, $status, $catId, $q, $personType, $exception);
    $pages = max(1, (int) ceil($total / LOG_PAGE_SIZE));
    $page  = min(max(1, $page), $pages);

    [$sql, $args] = log_filter_sql($type, $from, $to, $status, $catId, $q, $personType, $exception);
    $sql .= " ORDER BY l.logged_at DESC, l.id DESC LIMIT " . LOG_PAGE_SIZE
          . ' OFFSET ' . (($page - 1) * LOG_PAGE_SIZE);
    $st = db()->prepare($sql);
    $st->execute($args);

    return [$st->fetchAll(), $total, $page, $pages];
}

/** Pending records (verification queue) for the personnel workflow. */
function fetch_verify_rows(string $q): array
{
    $db   = db();
    $sql  = "SELECT l.*, c.name AS category_name, u.name AS recorder
             FROM logs l
             JOIN categories c ON c.id = l.category_id
             LEFT JOIN users u ON u.id = l.user_id
             WHERE l.verified = 0";
    $args = [];
    if ($q !== '') {
        $sql .= " AND (l.person LIKE ? OR l.item LIKE ? OR l.dept LIKE ?)";
        $like = '%' . $q . '%';
        array_push($args, $like, $like, $like);
    }
    $sql .= " ORDER BY l.person, l.logged_at DESC, l.id DESC LIMIT 300";
    $st = $db->prepare($sql);
    $st->execute($args);
    $rows = $st->fetchAll();

    if (!$rows) {
        return [];
    }

    // verified counterpart records (the IN/OUT record to check against)
    $persons = array_values(array_unique(array_column($rows, 'person')));
    $in      = implode(',', array_fill(0, count($persons), '?'));
    $refSt   = $db->prepare("SELECT * FROM logs WHERE verified = 1 AND person IN ($in)
                             ORDER BY logged_at DESC, id DESC LIMIT 100");
    $refSt->execute($persons);
    $byPerson = [];
    foreach ($refSt->fetchAll() as $r) {
        $byPerson[$r['person']][] = $r;
    }

    foreach ($rows as &$r) {
        $r['ref'] = null;
        foreach ($byPerson[$r['person']] ?? [] as $cand) {
            if ($cand['type'] !== $r['type']) {
                $r['ref'] = $cand;
                break;
            }
        }
    }
    unset($r);

    return $rows;
}

/** Open (pending) records for one person — shown while recording a crossing. */
function fetch_open_records(string $person): array
{
    if (trim($person) === '') {
        return [];
    }
    $st = db()->prepare("SELECT l.*, c.name AS category_name
                         FROM logs l JOIN categories c ON c.id = l.category_id
                         WHERE l.verified = 0 AND l.person LIKE ?
                         ORDER BY l.logged_at DESC, l.id DESC LIMIT 20");
    $st->execute(['%' . trim($person) . '%']);
    return $st->fetchAll();
}

/* ---------------------------------------------------------------- renders */

/** Link to another page of the Data Log, keeping the filters. */
function log_page_url(int $page): string
{
    $qs = [];
    foreach (['type', 'from', 'to', 'status', 'category_id', 'q', 'person_type', 'exceptions'] as $k) {
        $v = trim((string) ($_GET[$k] ?? ''));
        if ($v !== '') {
            $qs[$k] = $v;
        }
    }
    if ($page > 1) {
        $qs['page'] = (string) $page;
    }
    return 'log.php' . ($qs ? '?' . http_build_query($qs) : '');
}

/** Pager under the Data Log table — the page and the live fragment both use it. */
function render_log_pager(int $total, int $page, int $pages): void
{
    if ($pages <= 1) {
        return;
    }
    ?>
    <div class="pager">
      <span><?= number_format($total) ?> entries · page <?= $page ?> of <?= $pages ?></span>
      <span class="spacer"></span>
      <?php if ($page > 1): ?>
        <a class="btn btn-ghost btn-sm" href="<?= e(log_page_url($page - 1)) ?>">← Newer</a>
      <?php endif; ?>
      <?php if ($page < $pages): ?>
        <a class="btn btn-ghost btn-sm" href="<?= e(log_page_url($page + 1)) ?>">Older →</a>
      <?php endif; ?>
    </div>
    <?php
}

/** Data-log table body (or empty state). */
function render_log_table(array $logs, bool $admin): void
{
    if (!$logs) {
        echo '<div class="empty">' . te('No entries match these filters. Record one on the Input page.') . '</div>';
        return;
    }
    ?>
    <table>
      <thead>
        <tr>
          <th><?= te('Date / time') ?></th><th><?= te('Personnel') ?></th><th><?= te('Category') ?></th><th><?= te('Belongings / items') ?></th>
          <th class="num"><?= te('Qty') ?></th><th><?= te('Dir') ?></th><th><?= te('Gate') ?></th><th><?= te('Status') ?></th><th><?= te('Recorded by') ?></th><?php if ($admin): ?><th></th><?php endif; ?>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($logs as $r): ?>
        <tr>
          <td class="mono"><a href="history.php?entity=log&amp;id=<?= (int) $r['id'] ?>"
                 title="Open this entry and its audit trail"><?= e(date('Y-m-d H:i', strtotime($r['logged_at']))) ?></a></td>
          <td>
            <strong><?= e($r['person']) ?></strong>
            <?php if (($r['person_type'] ?? 'personnel') !== 'personnel'): ?>
              <?= person_type_badge($r['person_type']) ?>
            <?php endif; ?>
            <span class="muted"><?= $r['dept'] !== '' ? '· ' . e($r['dept']) : '' ?></span>
          </td>
          <td><span class="badge badge-neutral"><?= e($r['category_name']) ?></span></td>
          <td><?= e($r['item']) ?><?php if (($r['note'] ?? '') !== ''): ?><br><span class="muted" style="font-size:12px"><?= e($r['note']) ?></span><?php endif; ?></td>
          <td class="num"><?= (int) $r['qty'] ?></td>
          <td><span class="badge badge-<?= $r['type'] === 'in' ? 'in' : 'out' ?>"><?= $r['type'] === 'in' ? 'IN' : 'OUT' ?></span></td>
          <td class="muted"><?= e($r['gate']) ?></td>
          <td>
            <?php if ($r['verified']): ?>
              <span class="badge badge-in" title="by <?= e($r['verifier'] ?? '') ?> at <?= e($r['verified_at'] ?? '') ?>">✓ <?= te('verified') ?></span>
              <?php if (($r['verify_remark'] ?? '') !== ''): ?>
                <br><span class="muted" style="font-size:12px"><?= e($r['verify_remark']) ?></span>
              <?php endif; ?>
            <?php else: ?>
              <span class="badge badge-out"><?= te('pending') ?></span>
            <?php endif; ?>
            <?php if (($r['exception_state'] ?? 'none') !== 'none'): ?>
              <br><?= exception_state_badge((string) $r['exception_state']) ?>
            <?php endif; ?>
          </td>
          <td class="muted"><?= e($r['recorder'] ?? '—') ?></td>
          <?php if ($admin): ?>
            <td class="row-actions">
              <form method="post" action="log.php" onsubmit="return confirm('Delete this entry?')">
                <?= csrf_field() ?>
                <input type="hidden" name="ret" value="<?= e($_SERVER['QUERY_STRING'] ?? '') ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                <button class="btn btn-danger btn-xs" type="submit">Delete</button>
              </form>
            </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php
}

/** Verification queue, grouped by person, with the counterpart record. */
function render_verify_list(array $rows, bool $canVerify): void
{
    if (!$rows) {
        echo '<div class="empty">' . te('Nothing to verify — every record has been checked. 🎉') . '</div>';
        return;
    }

    $grouped = [];
    foreach ($rows as $r) {
        $grouped[$r['person']][] = $r;
    }

    // Quick remarks (e.g. belongings taken out but not returned yet). The value
    // stays the canonical English phrase so the record reads the same to
    // everyone; only the label shown at the desk follows the desk language.
    echo '<datalist id="verify-remarks">';
    foreach (array_merge(exception_remarks(), ['Returned as recorded']) as $preset) {
        echo '<option value="' . e($preset) . '">' . e(t($preset)) . '</option>';
    }
    echo '</datalist>';

    foreach ($grouped as $person => $list) {
        $dept = $list[0]['dept'];
        echo '<div class="vgroup">';
        echo '<div class="vgroup-head"><strong>' . e($person) . '</strong>'
           . (($list[0]['person_type'] ?? 'personnel') !== 'personnel'
                ? person_type_badge($list[0]['person_type']) : '')
           . '<span class="muted">' . e($dept) . '</span>'
           . '<span class="badge badge-out">' . count($list) . ' ' . te('pending') . '</span></div>';

        echo '<table><thead><tr>'
           . '<th>' . te('Recorded') . '</th><th>' . te('Dir') . '</th><th>' . te('Belongings / items') . '</th><th>' . te('Category') . '</th>'
           . '<th class="num">' . te('Qty') . '</th><th>' . te('Check against (opposite crossing)') . '</th>'
           . ($canVerify ? '<th class="col-remark">' . te('Remark / verify') . '</th>' : '')
           . '</tr></thead><tbody>';

        foreach ($list as $r) {
            $ref = $r['ref'];
            ?>
            <tr>
              <td class="mono"><?= e(date('d M · H:i', strtotime($r['logged_at']))) ?></td>
              <td><span class="badge badge-<?= $r['type'] === 'in' ? 'in' : 'out' ?>">
                    <?= $r['type'] === 'in' ? 'IN' : 'OUT' ?></span></td>
              <td>
                <strong><?= e($r['item']) ?></strong>
                <?php if (($r['note'] ?? '') !== ''): ?>
                  <br><span class="muted" style="font-size:12px"><?= e($r['note']) ?></span>
                <?php endif; ?>
                <?php if (!$ref): ?><br><span class="muted" style="font-size:11.5px"><?= te('no opposite record yet') ?></span><?php endif; ?>
              </td>
              <td class="muted"><?= e($r['category_name']) ?></td>
              <td class="num"><?= (int) $r['qty'] ?></td>
              <td>
                <?php if ($ref): ?>
                  <span class="badge badge-<?= $ref['type'] === 'in' ? 'in' : 'out' ?>">
                    <?= $ref['type'] === 'in' ? 'IN' : 'OUT' ?></span>
                  <span class="mono"><?= e(date('d M H:i', strtotime($ref['logged_at']))) ?></span>
                  — <?= e($ref['item']) ?> (<?= (int) $ref['qty'] ?>)
                  <?php if (($ref['verify_remark'] ?? '') !== ''): ?>
                    <br><span class="muted" style="font-size:11.5px"><?= e($ref['verify_remark']) ?></span>
                  <?php endif; ?>
                <?php else: ?>
                  <span class="muted">—</span>
                <?php endif; ?>
              </td>
              <?php if ($canVerify): ?>
                <td class="row-actions">
                  <form method="post" action="verify.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="ret" value="<?= e($_SERVER['QUERY_STRING'] ?? '') ?>">
                    <input type="hidden" name="action" value="verify">
                    <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                    <input class="remark-input" type="text" name="remark" list="verify-remarks" maxlength="255"
                           value="<?= e($r['verify_remark'] ?? '') ?>" placeholder="<?= te('Remark (optional)') ?>"
                           aria-label="<?= te('Remark (optional)') ?>" title="Optional — e.g. Belongings not returned">
                    <button class="btn btn-primary btn-xs" type="submit">✓ <?= te('Verify') ?></button>
                  </form>
                  <?php if (is_admin()): ?>
                    <form method="post" action="verify.php" onsubmit="return confirm('Delete this entry?')">
                      <?= csrf_field() ?>
                      <input type="hidden" name="ret" value="<?= e($_SERVER['QUERY_STRING'] ?? '') ?>">
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                      <button class="btn btn-danger btn-xs" type="submit">Delete</button>
                    </form>
                  <?php endif; ?>
                </td>
              <?php endif; ?>
            </tr>
            <?php
        }
        echo '</tbody></table></div>';
    }
}

/** Open-records panel for the Input page. */
function render_open_records(array $rows, string $person): void
{
    if (trim($person) === '') {
        echo '<div class="empty">' . te('Type a personnel name to show their open (unverified) records.') . '</div>';
        return;
    }
    if (!$rows) {
        echo '<div class="empty">No open records for “' . e($person) . '”.</div>';
        return;
    }
    echo '<table><thead><tr><th>' . te('Recorded') . '</th><th>' . te('Dir') . '</th><th>' . te('Belongings / items') . '</th>'
       . '<th>' . te('Category') . '</th><th class="num">' . te('Qty') . '</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr>'
           . '<td class="mono">' . e(date('d M · H:i', strtotime($r['logged_at']))) . '</td>'
           . '<td><span class="badge badge-' . ($r['type'] === 'in' ? 'in' : 'out') . '">'
           . ($r['type'] === 'in' ? 'IN' : 'OUT') . '</span></td>'
           . '<td>' . e($r['item']) . '</td>'
           . '<td class="muted">' . e($r['category_name']) . '</td>'
           . '<td class="num">' . (int) $r['qty'] . '</td>'
           . '</tr>';
    }
    echo '</tbody></table>';
}

/**
 * Exception register table — belongings that went out and did not come back.
 *
 * Open cases first. Closing asks for a short note (what happened), because
 * "closed" without a reason is exactly the note the audit trail is for.
 * Used by the Verify page; the Data Log shows the same rows through the
 * `exceptions` filter.
 */
function render_exception_table(array $rows, bool $canClose = false): void
{
    if (!$rows) {
        echo '<div class="empty">' . te('No open exceptions.') . '</div>';
        return;
    }
    $ret = e((string) ($_SERVER['QUERY_STRING'] ?? ''));
    ?>
    <table>
      <thead>
        <tr>
          <th><?= te('Opened') ?></th><th><?= te('Personnel') ?></th><th><?= te('Belongings') ?></th>
          <th class="num"><?= te('Qty') ?></th><th><?= te('Dir') ?></th><th><?= te('Gate') ?></th>
          <th><?= te('Note') ?></th><th><?= te('Status') ?></th>
          <?php if ($canClose): ?><th></th><?php endif; ?>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td class="mono"><?= e(date('d M · H:i', strtotime((string) $r['logged_at']))) ?></td>
          <td>
            <strong><?= e($r['person']) ?></strong>
            <?php if (($r['person_type'] ?? 'personnel') !== 'personnel'): ?>
              <?= person_type_badge($r['person_type']) ?>
            <?php endif; ?>
            <span class="muted"><?= $r['dept'] !== '' ? '· ' . e($r['dept']) : '' ?></span>
          </td>
          <td><?= e($r['item']) ?></td>
          <td class="num"><?= (int) $r['qty'] ?></td>
          <td><span class="badge badge-<?= $r['type'] === 'in' ? 'in' : 'out' ?>"><?= $r['type'] === 'in' ? 'IN' : 'OUT' ?></span></td>
          <td class="muted"><?= e($r['gate']) ?></td>
          <td>
            <?php if (($r['verify_remark'] ?? '') !== ''): ?>
              <span class="muted" style="font-size:12px"><?= e($r['verify_remark']) ?></span>
            <?php else: ?>
              <span class="muted">—</span>
            <?php endif; ?>
            <?php if (($r['exception_note'] ?? '') !== ''): ?>
              <br><span class="muted" style="font-size:11.5px"><?= e($r['exception_note']) ?></span>
            <?php endif; ?>
          </td>
          <td>
            <?= exception_state_badge((string) $r['exception_state']) ?>
            <?php if (($r['exception_state'] ?? '') === 'closed'): ?>
              <br><span class="muted" style="font-size:11.5px">
                <?= e($r['closer'] ?? '—') ?> · <?= e(date('d M H:i', strtotime((string) $r['exception_closed_at']))) ?>
              </span>
            <?php else: ?>
              <br><span class="muted" style="font-size:11.5px"><?= e($r['verifier'] ?? '—') ?>
                · <?= e(date('d M H:i', strtotime((string) $r['logged_at']))) ?></span>
            <?php endif; ?>
          </td>
          <?php if ($canClose): ?>
            <td class="row-actions">
              <?php if (($r['exception_state'] ?? '') === 'open'): ?>
                <form method="post" action="verify.php">
                  <?= csrf_field() ?>
                  <input type="hidden" name="ret" value="<?= $ret ?>">
                  <input type="hidden" name="action" value="close_exception">
                  <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                  <input class="remark-input" type="text" name="note" maxlength="255"
                         placeholder="<?= te('Why is it closed?') ?>" aria-label="<?= te('Why is it closed?') ?>">
                  <button class="btn btn-primary btn-xs" type="submit"><?= te('Close exception') ?></button>
                </form>
              <?php else: ?>
                <form method="post" action="verify.php">
                  <?= csrf_field() ?>
                  <input type="hidden" name="ret" value="<?= $ret ?>">
                  <input type="hidden" name="action" value="reopen_exception">
                  <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                  <button class="btn btn-ghost btn-xs" type="submit"><?= te('Reopen') ?></button>
                </form>
              <?php endif; ?>
            </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php
}
