<?php

declare(strict_types=1);

namespace Modulento\Core\Content;

use Closure;
use Modulento\Core\Support\Clock;
use Modulento\Core\Support\Settings;
use PDO;
use PDOException;

/**
 * Unpublished changes to the home page and the content pages. Every change is
 * a step holding the whole page, so undo and redo only choose another step and
 * publishing copies the chosen one to where visitors read it (HomeLayout,
 * Pages). Those two always hold what is published and know nothing of drafts.
 *
 * A document is {blocks: the blocks as stored, titles: page titles changed in
 * the draft, by language}. "Scope" names the page: "home", "page:<id>" or
 * "ext:<id>" for a page of an extension (Registrar::blockPage()).
 */
final class Drafts
{
    private const MAX_STEPS = 50;
    /** Changes to the same thing within this many seconds are one step (dragging through a colour, say). */
    private const MERGE_SECONDS = 3;

    /** @var array<string, array<string, mixed>|null> the draft rows read in this request */
    private array $rows = [];

    /**
     * @param Closure(): array<string, array<string, mixed>> $blockTypes App::pageBlockTypes()
     * @param ?Closure(string): ?array{load: Closure(): array, save: Closure(array): void} $blockPage a page of an extension by its scope
     */
    public function __construct(private PDO $db, private Settings $settings, private HomeLayout $home, private Pages $pages, private Closure $blockTypes, private ?Closure $blockPage = null)
    {
    }

    /** @return ?array{load: Closure(): array, save: Closure(array): void} null also while the extension is switched off */
    private function blockPage(string $scope): ?array
    {
        return $this->blockPage === null ? null : ($this->blockPage)($scope);
    }

    public static function pageId(string $scope): ?int
    {
        return str_starts_with($scope, 'page:') ? (int) substr($scope, 5) : null;
    }

    /**
     * What the editor works on: the draft, or the published page while there is none.
     *
     * @return ?array{blocks: list<array<string, mixed>>, titles: array<string, string>} null for a page that does not exist
     */
    public function document(string $scope): ?array
    {
        if (str_starts_with($scope, 'ext:') && $this->blockPage($scope) === null) {
            return null;
        }
        $row = $this->row($scope);
        $step = $row === null ? null : $this->step($scope, (int) $row['seq']);
        if ($step === null) {
            return $this->published($scope);
        }
        $data = json_decode((string) $step['data'], true);

        return [
            'blocks' => HomeLayout::normalise(is_array($data['blocks'] ?? null) ? $data['blocks'] : [], ($this->blockTypes)()),
            'titles' => is_array($data['titles'] ?? null) ? $data['titles'] : [],
        ];
    }

    /** @return ?array{blocks: list<array<string, mixed>>, titles: array<string, string>} */
    private function published(string $scope): ?array
    {
        if (str_starts_with($scope, 'ext:')) {
            $page = $this->blockPage($scope);

            return $page === null ? null : ['blocks' => HomeLayout::normalise(($page['load'])(), ($this->blockTypes)()), 'titles' => []];
        }
        $id = self::pageId($scope);
        if ($id === null) {
            return ['blocks' => $this->home->blocks(($this->blockTypes)()), 'titles' => []];
        }

        return $this->pages->find($id) === null ? null : ['blocks' => $this->pages->blocksFor($id, ($this->blockTypes)()), 'titles' => []];
    }

    /**
     * For the editing bar.
     *
     * @return array{version: int, dirty: bool, can_undo: bool, can_redo: bool, live_changed: bool, page_draft: bool, updated_at: ?string, updated_by: ?int}
     */
    public function state(string $scope): array
    {
        // Not to be confused with the draft of its blocks: the page as a whole is not public yet.
        $id = self::pageId($scope);
        $pageDraft = $id !== null && ($this->pages->find($id)['status'] ?? 'published') !== 'published';
        $row = $this->row($scope);
        if ($row === null) {
            return ['version' => 0, 'dirty' => false, 'can_undo' => false, 'can_redo' => false, 'live_changed' => false, 'page_draft' => $pageDraft, 'updated_at' => null, 'updated_by' => null];
        }
        $range = $this->db->prepare('SELECT MIN(seq) AS first, MAX(seq) AS last FROM layout_step WHERE scope = :scope');
        $range->execute(['scope' => $scope]);
        $range = $range->fetch();
        $liveChanged = $row['base_hash'] !== $this->liveHash($scope);

        return [
            'version' => (int) $row['version'],
            // Undone back to the start is the same as nothing changed.
            'dirty' => $liveChanged || !$this->sameAsPublished($scope),
            'can_undo' => (int) $row['seq'] > (int) $range['first'],
            'can_redo' => (int) $row['seq'] < (int) $range['last'],
            'live_changed' => $liveChanged,
            'page_draft' => $pageDraft,
            'updated_at' => (string) $row['updated_at'],
            'updated_by' => $row['updated_by'] === null ? null : (int) $row['updated_by'],
        ];
    }

    private function sameAsPublished(string $scope): bool
    {
        $draft = $this->document($scope);
        $live = $this->published($scope);
        if ($draft === null || $live === null) {
            return $draft === $live;
        }
        $id = self::pageId($scope);
        foreach ($draft['titles'] as $locale => $title) {
            if ($id !== null && ($this->pages->find($id)['translations'][$locale]['title'] ?? null) !== $title) {
                return false;
            }
        }

        // As text: for PHP's == the texts "10" and "10.00" would be the same.
        return self::encode(['titles' => []] + $draft) === self::encode(['titles' => []] + $live);
    }

    /**
     * Adds a step.
     *
     * @param array{blocks: list<array<string, mixed>>, titles: array<string, string>} $document
     * @param ?int $version the version the change was made on; null skips the comparison
     * @param string $tag what was changed: several changes in a row with the same one become a single step
     * @throws DraftException
     */
    public function write(string $scope, array $document, ?int $version, string $tag = '', ?int $accountId = null): void
    {
        $this->change($scope, $version, function (?array $row) use ($scope, $document, $tag, $accountId): void {
            $data = self::encode($document);
            if ($row === null) {
                $start = self::encode($this->published($scope) ?? ['blocks' => [], 'titles' => []]);
                if ($start === $data) {
                    return;
                }
                // The published page is the first step, so the first change can be undone too.
                $this->db->prepare('INSERT INTO layout_draft (scope, seq, version, base_hash, updated_by, updated_at) VALUES (:scope, 1, :version, :hash, :by, :now)')
                    ->execute(['scope' => $scope, 'version' => (int) (microtime(true) * 1000), 'hash' => $this->liveHash($scope), 'by' => $accountId, 'now' => Clock::now()]);
                $this->insertStep($scope, 0, '', $start);
                $this->insertStep($scope, 1, $tag, $data);

                return;
            }

            $seq = (int) $row['seq'];
            $current = $this->step($scope, $seq);
            if ($current !== null && self::encode($this->document($scope) ?? $document) === $data) {
                return;
            }
            $redo = $this->db->prepare('DELETE FROM layout_step WHERE scope = :scope AND seq > :seq');
            $redo->execute(['scope' => $scope, 'seq' => $seq]);
            // Not onto a step that was just undone to: that one has to stay reachable.
            $merge = $tag !== '' && $current !== null && $current['tag'] === $tag && $redo->rowCount() === 0
                && strtotime((string) $row['updated_at'] . ' UTC') >= strtotime(Clock::now() . ' UTC') - self::MERGE_SECONDS;
            if ($merge) {
                $this->db->prepare('UPDATE layout_step SET data = :data WHERE scope = :scope AND seq = :seq')
                    ->execute(['data' => $data, 'scope' => $scope, 'seq' => $seq]);
            } else {
                $seq++;
                $this->insertStep($scope, $seq, $tag, $data);
                $this->db->prepare('DELETE FROM layout_step WHERE scope = :scope AND seq < :oldest')
                    ->execute(['scope' => $scope, 'oldest' => $seq - self::MAX_STEPS]);
            }
            $this->touch($scope, $row, $seq, $accountId);
        });
    }

    /** One step back (-1) or forward (1); does nothing at either end. @throws DraftException */
    public function move(string $scope, int $direction, ?int $version, ?int $accountId = null): void
    {
        $this->change($scope, $version, function (?array $row) use ($scope, $direction, $accountId): void {
            if ($row !== null && $this->step($scope, (int) $row['seq'] + $direction) !== null) {
                $this->touch($scope, $row, (int) $row['seq'] + $direction, $accountId);
            }
        });
    }

    /**
     * Makes the draft the published page and ends it. A content page that was not
     * public at all until now becomes so, also when its blocks did not change.
     *
     * @param bool $force also when the published page changed since the draft was started
     * @throws DraftException
     */
    public function publish(string $scope, ?int $version, bool $force = false): void
    {
        $this->change($scope, $version, function (?array $row) use ($scope, $force): void {
            $document = $this->document($scope);
            $id = self::pageId($scope);
            if ($row === null || $document === null) {
                if ($id !== null) {
                    $this->pages->publish($id);
                }
                return;
            }
            if (!$force && $row['base_hash'] !== $this->liveHash($scope)) {
                throw new DraftException(DraftException::LIVE_CHANGED);
            }
            if (str_starts_with($scope, 'ext:')) {
                $page = $this->blockPage($scope);
                if ($page === null) {
                    return;
                }
                ($page['save'])(array_slice($document['blocks'], 0, HomeLayout::MAX_BLOCKS));
            } elseif ($id === null) {
                $this->home->save($document['blocks'], ($this->blockTypes)());
            } else {
                $this->pages->saveBlocks($id, $document['blocks'], ($this->blockTypes)());
                foreach ($document['titles'] as $locale => $title) {
                    $this->pages->setText($id, (string) $locale, 'title', $title);
                }
                $this->pages->publish($id);
            }
            $this->remove($scope);
        });
    }

    /** Throws the draft away; the published page stays as it is. */
    public function discard(string $scope): void
    {
        try {
            $this->remove($scope);
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02') {
                throw $e;
            }
        }
        unset($this->rows[$scope]);
    }

    private function remove(string $scope): void
    {
        $this->db->prepare('DELETE FROM layout_step WHERE scope = :scope')->execute(['scope' => $scope]);
        $this->db->prepare('DELETE FROM layout_draft WHERE scope = :scope')->execute(['scope' => $scope]);
    }

    /** @param Closure(?array<string, mixed>): void $do */
    private function change(string $scope, ?int $version, Closure $do): void
    {
        unset($this->rows[$scope]);
        $this->db->beginTransaction();
        try {
            $row = $this->row($scope, true);
            if ($version !== null && $version !== (int) ($row['version'] ?? 0)) {
                throw new DraftException(DraftException::OUTDATED);
            }
            $do($row);
            $this->db->commit();
        } catch (PDOException $e) {
            $this->db->rollBack();
            // 23000: two first changes at the same moment, the other one was faster.
            throw match ((string) $e->getCode()) {
                '42S02' => new DraftException(DraftException::UNAVAILABLE),
                '23000' => new DraftException(DraftException::OUTDATED),
                default => $e,
            };
        } catch (DraftException $e) {
            $this->db->rollBack();
            throw $e;
        } finally {
            unset($this->rows[$scope]);
        }
    }

    /** @param array<string, mixed> $row the draft as it was read; if it is no longer that, somebody else was faster */
    private function touch(string $scope, array $row, int $seq, ?int $accountId): void
    {
        $update = $this->db->prepare('UPDATE layout_draft SET seq = :seq, version = :next, updated_by = :by, updated_at = :now WHERE scope = :scope AND version = :version');
        $update->execute(['seq' => $seq, 'next' => (int) $row['version'] + 1, 'by' => $accountId, 'now' => Clock::now(), 'scope' => $scope, 'version' => (int) $row['version']]);
        if ($update->rowCount() !== 1) {
            throw new DraftException(DraftException::OUTDATED);
        }
    }

    /** @return ?array<string, mixed> */
    private function row(string $scope, bool $strict = false): ?array
    {
        if (array_key_exists($scope, $this->rows)) {
            return $this->rows[$scope];
        }
        try {
            $stmt = $this->db->prepare('SELECT * FROM layout_draft WHERE scope = :scope');
            $stmt->execute(['scope' => $scope]);

            return $this->rows[$scope] = $stmt->fetch() ?: null;
        } catch (PDOException $e) {
            // Right after an update's files were copied: no drafts yet, the page still shows.
            if ($strict || $e->getCode() !== '42S02') {
                throw $e;
            }

            return null;
        }
    }

    /** @return ?array{tag: string, data: string} */
    private function step(string $scope, int $seq): ?array
    {
        $stmt = $this->db->prepare('SELECT tag, data FROM layout_step WHERE scope = :scope AND seq = :seq');
        $stmt->execute(['scope' => $scope, 'seq' => $seq]);

        return $stmt->fetch() ?: null;
    }

    private function insertStep(string $scope, int $seq, string $tag, string $data): void
    {
        $this->db->prepare('INSERT INTO layout_step (scope, seq, tag, data) VALUES (:scope, :seq, :tag, :data)')
            ->execute(['scope' => $scope, 'seq' => $seq, 'tag' => substr($tag, 0, 64), 'data' => $data]);
    }

    /** Of the stored text itself: reading it depends on which extensions are on right now. */
    private function liveHash(string $scope): string
    {
        if (str_starts_with($scope, 'ext:')) {
            $page = $this->blockPage($scope);

            return sha1($page === null ? '' : json_encode(($page['load'])(), JSON_THROW_ON_ERROR));
        }
        $id = self::pageId($scope);
        if ($id === null) {
            return sha1($this->settings->get(HomeLayout::SETTING));
        }
        $page = $this->pages->find($id);

        return sha1(($page['blocks'] ?? '') . json_encode(array_map(fn (array $text): string => (string) $text['title'], $page['translations'] ?? [])));
    }

    private static function encode(array $document): string
    {
        return json_encode(['blocks' => $document['blocks'], 'titles' => $document['titles']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
