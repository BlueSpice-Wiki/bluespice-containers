<?php

namespace MediaWiki\Extension\CollabPads\Backend;

use MediaWiki\Extension\CollabPads\Backend\Model\Change;
use MediaWiki\Extension\CollabPads\Backend\Model\Transaction;
use MediaWiki\Extension\CollabPads\Backend\Session\HistoryUnavailableException;
use MediaWiki\Extension\CollabPads\Backend\Session\SessionState;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use UnexpectedValueException;

/**
 * Port of ve.dm.RebaseServer#applyChange and ve.dm.Change.static.rebaseUncommittedChange
 *
 * Works on in-memory session state only; does no I/O. Tested against
 * VisualEditor's JavaScript implementation (tests/parity, RebaserParityTest).
 */
class Rebaser implements LoggerAwareInterface {

	public const OUTCOME_ACCEPTED = 'accepted';
	public const OUTCOME_PARTIAL = 'partial';
	public const OUTCOME_REJECTED = 'rejected';

	/** @var LoggerInterface */
	private LoggerInterface $logger;

	public function __construct() {
		$this->logger = new NullLogger();
	}

	/**
	 * @param LoggerInterface $logger
	 */
	public function setLogger( LoggerInterface $logger ): void {
		$this->logger = $logger;
	}

	/**
	 * Attempt to rebase and apply a change to the session history.
	 *
	 * @param SessionState $state
	 * @param int $authorId
	 * @param int $backtrack How many transactions are backtracked from the previous submission
	 * @param Change $change
	 * @return Change Accepted change (or initial segment thereof), as rebased; may be empty
	 * @throws UnexpectedValueException If the submission does not fit the author's state
	 * @throws HistoryUnavailableException If needed history is not in memory (state unchanged)
	 */
	public function applyChange( SessionState $state, int $authorId, int $backtrack, Change $change ): Change {
		$author = $state->getAuthor( $authorId );
		if ( !$author ) {
			throw new UnexpectedValueException( "Unknown author $authorId" );
		}
		$base = $author->continueBase ?? $change->truncate( 0 );
		$rejections = $author->rejections;
		$txIn = $change->getLength();

		if ( $rejections > $backtrack ) {
			// Follow-on does not fully acknowledge outstanding conflicts: reject entirely
			$author->rejections = $rejections - $backtrack + $change->getLength();
			$this->logMetric( $state, $authorId, self::OUTCOME_REJECTED, $txIn, 0, $backtrack, $author->rejections );
			// As upstream: an empty change, which is not broadcast
			return $state->history->emptyChange();
		}
		if ( $rejections < $backtrack ) {
			throw new UnexpectedValueException( "Backtrack=$backtrack > $rejections=rejections" );
		}

		if ( $change->getStart() > $base->getStart() ) {
			// Remote has rebased some committed changes into its history since base was built.
			// They are guaranteed to be equivalent to the start of base.
			$base = $base->mostRecent( $change->getStart() );
		}
		$historyFrom = $base->getStart() + $base->getLength();
		if ( $historyFrom < $state->history->getStart() ) {
			throw new HistoryUnavailableException( $historyFrom );
		}
		$base = $base->concat( $state->history->mostRecent( $historyFrom ) );

		$result = $this->rebaseUncommittedChange( $base, $change );
		$rejections = $result['rejected'] ? $result['rejected']->getLength() : 0;
		$state->history->push( $result['rebased'] );
		$author->rejections = $rejections;
		$author->continueBase = $result['transposedHistory'];

		$this->logMetric(
			$state, $authorId, $rejections > 0 ? self::OUTCOME_PARTIAL : self::OUTCOME_ACCEPTED,
			$txIn, $result['rebased']->getLength(), $backtrack, $rejections
		);
		return $result['rebased'];
	}

	/**
	 * Port of ve.dm.Change.static.rebaseUncommittedChange
	 *
	 * @param Change $history
	 * @param Change $uncommitted
	 * @return array [ 'rebased' => Change, 'transposedHistory' => Change, 'rejected' => Change|null ]
	 * @throws UnexpectedValueException
	 */
	public function rebaseUncommittedChange( Change $history, Change $uncommitted ): array {
		if ( $history->getStart() !== $uncommitted->getStart() ) {
			throw new UnexpectedValueException(
				'Different starts: ' . $history->getStart() . ' and ' . $uncommitted->getStart()
			);
		}
		$transactionsA = $history->getTransactions();
		$transactionsB = $uncommitted->getTransactions();
		$storesA = $history->getStores();
		$storesB = $uncommitted->getStores();
		$selectionsA = $history->getSelections();
		$selectionsB = $uncommitted->getSelections();
		$rejected = null;

		// For each element b_i of transactionsB, rebase the whole list transactionsA over b_i.
		// If any rebase b_i|a_j fails, stop rebasing at b_i. See ve.dm.Change for details.
		$countB = count( $transactionsB );
		for ( $i = 0; $i < $countB; $i++ ) {
			$b = $transactionsB[$i];
			$storeB = $storesB[$i];
			$rebasedTransactionsA = [];
			$rebasedStoresA = [];
			foreach ( $transactionsA as $j => $a ) {
				$storeA = $storesA[$j];
				if ( $b->getAuthor() < $a->getAuthor() ) {
					$rebases = array_reverse( self::rebaseTransactions( $b, $a ) );
				} else {
					$rebases = self::rebaseTransactions( $a, $b );
				}
				if ( $rebases[0] === null ) {
					$rejected = $uncommitted->mostRecent( $uncommitted->getStart() + $i );
					$transactionsB = array_slice( $transactionsB, 0, $i );
					$storesB = array_slice( $storesB, 0, $i );
					$selectionsB = [];
					break 2;
				}
				$rebasedTransactionsA[$j] = $rebases[0];
				$rebasedStoresA[$j] = $storeA->difference( $storeB );
				$b = $rebases[1];
				$storeB = $storeB->difference( $storeA );
			}
			$transactionsA = $rebasedTransactionsA;
			$storesA = $rebasedStoresA;
			$transactionsB[$i] = $b;
			$storesB[$i] = $storeB;
		}

		// Length calculations below assume no removal of empty rebased transactions
		$rebased = new Change(
			$uncommitted->getStart() + count( $transactionsA ),
			$transactionsB,
			$storesB
		);
		$transposedHistory = new Change(
			$history->getStart() + count( $transactionsB ),
			$transactionsA,
			$storesA
		);
		foreach ( $selectionsB as $authorId => $selection ) {
			$rebased->setSelection( $authorId, $selection->translateByChange( $transposedHistory, $authorId ) );
		}
		foreach ( $selectionsA as $authorId => $selection ) {
			$transposedHistory->setSelection( $authorId, $selection->translateByChange( $rebased, $authorId ) );
		}
		return [
			'rebased' => $rebased,
			'transposedHistory' => $transposedHistory,
			'rejected' => $rejected
		];
	}

	/**
	 * Port of ve.dm.Change.static.rebaseTransactions
	 *
	 * @param Transaction $a
	 * @param Transaction $b
	 * @return array [ a rebased over b, b rebased over a ], or [ null, null ] on conflict
	 */
	public static function rebaseTransactions( Transaction $a, Transaction $b ): array {
		$a = clone $a;
		$b = clone $b;
		$infoA = $a->getActiveRangeAndLengthDiff();
		$infoB = $b->getActiveRangeAndLengthDiff();

		if ( $infoA['start'] === null || $infoB['start'] === null ) {
			// One of the transactions is a no-op: only need to adjust its retain length.
			// We can safely adjust both, because the no-op must have diff 0
			$a->adjustRetain( 'start', $infoB['diff'] );
			$b->adjustRetain( 'start', $infoA['diff'] );
		} elseif ( $infoA['end'] <= $infoB['start'] ) {
			// This includes the case where both transactions are insertions at the same point
			$b->adjustRetain( 'start', $infoA['diff'] );
			$a->adjustRetain( 'end', $infoB['diff'] );
		} elseif ( $infoB['end'] <= $infoA['start'] ) {
			$a->adjustRetain( 'start', $infoB['diff'] );
			$b->adjustRetain( 'end', $infoA['diff'] );
		} else {
			// The active ranges overlap: conflict
			return [ null, null ];
		}
		return [ $a, $b ];
	}

	/**
	 * One scalar log line per rebase attempt, cheap enough for the hot path.
	 * See doc/rebase-metrics in the documentation.
	 *
	 * @param SessionState $state
	 * @param int $authorId
	 * @param string $outcome
	 * @param int $txIn
	 * @param int $txApplied
	 * @param int $backtrack
	 * @param int $rejectionsAfter
	 */
	private function logMetric(
		SessionState $state, int $authorId, string $outcome, int $txIn, int $txApplied,
		int $backtrack, int $rejectionsAfter
	): void {
		$this->logger->debug( 'REBASE_METRIC', [
			'sessionId' => $state->id,
			'authorId' => $authorId,
			'outcome' => $outcome,
			'txIn' => $txIn,
			'txApplied' => $txApplied,
			'txRejected' => $txIn - $txApplied,
			'backtrack' => $backtrack,
			'rejectionsAfter' => $rejectionsAfter
		] );
	}
}
