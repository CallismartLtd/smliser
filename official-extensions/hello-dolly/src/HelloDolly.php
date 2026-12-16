<?php
/**
 * Hello Dolly quote class file.
 *
 * @package Callismart\HelloDolly
 */

declare( strict_types = 1 );

namespace Callismart\HelloDolly;

/**
 * Supplies the quote shown in the dashboards.
 */
final class HelloDolly {

	/**
	 * Get all available quotes.
	 *
	 * @return string[]
	 */
	public static function quotes() : array {
		return [
			smliser__( 'Every meaningful achievement begins with the decision to try.' ),
			smliser__( 'Take pride in the details; they are what make good work exceptional.' ),
			smliser__( 'A little patience today can save a great deal of effort tomorrow.' ),
			smliser__( 'You do not need to see the whole path to take the next step.' ),
			smliser__( 'Good things take shape when effort meets intention.' ),
			smliser__( 'The quality of your work reflects the care you put into it.' ),
			smliser__( 'Every challenge is an opportunity to understand something better.' ),
			smliser__( 'Keep your standards high and your approach simple.' ),
			smliser__( 'A better solution often begins with a better question.' ),
			smliser__( 'Make room for improvement, even when things are working well.' ),
			smliser__( 'The discipline to continue matters more than the excitement to begin.' ),
			smliser__( 'Good foundations make ambitious ideas possible.' ),
			smliser__( 'Do not confuse a slower pace with a lack of progress.' ),
			smliser__( 'The smallest details can make the biggest difference.' ),
			smliser__( 'Every problem understood is one step closer to being solved.' ),
			smliser__( 'Let your work speak through its usefulness and quality.' ),
			smliser__( 'A fresh perspective can turn an old problem into a new opportunity.' ),
			smliser__( 'Be willing to improve what you already know how to do.' ),
			smliser__( 'The effort you invest today becomes the confidence you carry tomorrow.' ),
			smliser__( 'A good process makes excellent results easier to repeat.' ),
			smliser__( 'Focus on creating value, and let the results follow.' ),
			smliser__( 'There is strength in doing ordinary things exceptionally well.' ),
			smliser__( 'Learn from yesterday, work with today, and prepare for tomorrow.' ),
			smliser__( 'Clarity is the beginning of efficiency.' ),
			smliser__( 'The courage to begin is often the hardest part of progress.' ),
			smliser__( 'A meaningful improvement is better than a perfect intention.' ),
			smliser__( 'Give every challenge the attention it deserves, not the worry it demands.' ),
			smliser__( 'Great results are built through many small acts of commitment.' ),
			smliser__( 'Keep learning; yesterday’s knowledge is tomorrow’s foundation.' ),
			smliser__( 'The best way forward is the one that creates lasting value.' ),
			smliser__( 'Good judgment grows through experience and reflection.' ),
			smliser__( 'Make your next attempt better than your last.' ),
			smliser__( 'A well-finished task creates space for a better beginning.' ),
			smliser__( 'Do meaningful work, even when the rewards are not immediate.' ),
			smliser__( 'Simplicity is not the absence of effort; it is the result of thoughtful effort.' ),
			smliser__( 'The ability to adapt is one of the greatest tools for progress.' ),
			smliser__( 'Every improvement begins with the willingness to question the ordinary.' ),
			smliser__( 'Build with purpose, improve with patience, and finish with care.' ),
			smliser__( 'A strong vision becomes reality through consistent execution.' ),
			smliser__( 'Never underestimate the value of doing something properly.' ),
			smliser__( 'The lessons in difficult moments often become the strengths of tomorrow.' ),
			smliser__( 'Make decisions with care and move forward with confidence.' ),
			smliser__( 'A good beginning deserves an equally thoughtful finish.' ),
			smliser__( 'Progress becomes sustainable when improvement becomes a habit.' ),
			smliser__( 'The work you do with care today creates opportunities for tomorrow.' ),
			smliser__( 'Be curious enough to learn and humble enough to improve.' ),
			smliser__( 'A clear purpose makes difficult work easier to navigate.' ),
			smliser__( 'Do not wait for perfect conditions to make meaningful progress.' ),
			smliser__( 'Every finished task is proof that intention can become action.' ),
			smliser__( 'Invest your energy in what you can improve.' ),
			smliser__( 'Good work is a combination of patience, purpose, and persistence.' ),
			smliser__( 'Think carefully, act deliberately, and keep moving forward.' ),
			smliser__( 'The value of an idea is revealed by what it helps accomplish.' ),
			smliser__( 'Make progress your priority, not perfection your obstacle.' ),
			smliser__( 'Strong results come from decisions made with intention.' ),
			smliser__( 'Treat every opportunity to learn as an opportunity to grow.' ),
			smliser__( 'The future becomes clearer when you take responsibility for today.' ),
			smliser__( 'A reliable solution is worth more than an impressive shortcut.' ),
			smliser__( 'Stay focused on the work that makes a meaningful difference.' ),
			smliser__( 'Excellence is built through choices repeated with care.' ),
			smliser__( 'Keep creating, keep refining, and keep finding better ways.' ),

		];
	}

	/**
	 * Get the quote for the current day.
	 *
	 * @return string
	 */
	public static function quote() : string {
		$quotes = self::quotes();

		return $quotes[ (int) gmdate( 'z' ) % count( $quotes ) ];
	}
}
