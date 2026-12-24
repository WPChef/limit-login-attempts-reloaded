<?php
/**
 * Chart circle failed attempts today
 *
 * All copy (title, description, tooltip, premium label) comes from
 * $chart_circle_data provided by the controller.
 *
 * @var string $active_app
 * @var array  $chart_circle_data
 * @var bool   $is_tab_dashboard
 * @var array  $security_dashboard_cta Optional dashboard CTA supplied by
 *                                     DashboardRiskRenderer::build_dashboard_widget_vars
 *                                     with url/label keys; empty elsewhere.
 *
 */

use LLAR\Core\Helpers;

if ( empty( $chart_circle_data ) || ! is_array( $chart_circle_data ) ) {
	return;
}

$retries_chart_title = isset( $chart_circle_data['retries_chart_title'] ) ? $chart_circle_data['retries_chart_title'] : '';
$retries_chart_desc  = isset( $chart_circle_data['retries_chart_desc'] ) ? $chart_circle_data['retries_chart_desc'] : '';
$retries_chart_color = isset( $chart_circle_data['retries_chart_color'] ) ? $chart_circle_data['retries_chart_color'] : '#97F6C8';
$retries_count       = isset( $chart_circle_data['retries_count'] ) ? (int) $chart_circle_data['retries_count'] : 0;
$hint_tooltip        = isset( $chart_circle_data['hint_tooltip'] ) ? $chart_circle_data['hint_tooltip'] : '';
$security_dashboard_cta = isset( $security_dashboard_cta ) && is_array( $security_dashboard_cta ) ? $security_dashboard_cta : array();
$security_dashboard_url = isset( $security_dashboard_cta['url'] ) ? $security_dashboard_cta['url'] : '';
$security_dashboard_label = isset( $security_dashboard_cta['label'] ) ? $security_dashboard_cta['label'] : '';
$premium_label       = isset( $chart_circle_data['premium_label'] ) ? $chart_circle_data['premium_label'] : '';
?>

<div class="section-title__new">
	<?php if ( isset( $is_tab_dashboard ) && $is_tab_dashboard ) : ?>
        <span class="llar-label">
            <?php _e( 'Failed Login Attempts', 'limit-login-attempts-reloaded' ); ?>
            <span class="hint_tooltip-parent">
                <span class="dashicons dashicons-editor-help"></span>
                <div class="hint_tooltip">
                    <div class="hint_tooltip-content">
                        <?php echo esc_attr( $hint_tooltip ); ?>
                    </div>
                </div>
            </span>
        </span>
	<?php else : ?>
        <span class="llar-label__url">
        </span>
	<?php endif; ?>
	<?php if ( $premium_label ) : ?>
		<?php echo '<span class="llar-premium-label"><span class="dashicons dashicons-saved"></span>' . esc_html( $premium_label ) . '</span>'; ?>
	<?php endif; ?>
</div>
<div class="section-content">
    <div class="chart">
        <div class="doughnut-chart-wrap">
            <canvas id="llar-attack-velocity-chart"></canvas>
        </div>
        <span class="llar-retries-count"><?php echo esc_html( Helpers::short_number( $retries_count ) ); ?></span>
    </div>
</div>

<script type="text/javascript">
    ( function() {

        var ctx = document.getElementById( 'llar-attack-velocity-chart' ).getContext( '2d' );

        // Add a shadow on the graph
        let shadow_fill = ctx.fill;
        ctx.fill = function () {
            ctx.save();
            ctx.shadowColor = '<?php echo esc_js( $retries_chart_color ) ?>';
            ctx.shadowBlur = 10;
            ctx.shadowOffsetX = 0;
            ctx.shadowOffsetY = 3;
            shadow_fill.apply( this, arguments )
            ctx.restore();
        };

        let llar_retries_chart = new Chart( ctx, {
            type: 'doughnut',
            data: {
                datasets: [{
                    data: [1],
                    value: <?php echo esc_js( $retries_count ); ?>,
                    backgroundColor: ['<?php echo esc_js( $retries_chart_color ); ?>'],
                    borderWidth: 0,
                }]
            },
            options: {
                layout: {
                    padding: {
                        bottom: 10,
                    },
                },
                responsive: true,
                cutout: 65,
                title: {
                    display: false,
                },
                plugins: {
                    tooltip: {
                        enabled: false,
                    }
                },
            }
        } );

    } )();
</script>
<div class="title<?php echo $active_app !== 'local' ? ' title-big' : ''?>"><?php echo esc_html( $retries_chart_title ); ?></div>
<?php if ( ! empty( $security_dashboard_url ) && ! empty( $security_dashboard_label ) ) : ?>
	<a class="button button-primary llar-widget-security-dashboard-btn" href="<?php echo esc_url( $security_dashboard_url ); ?>">
		<?php echo esc_html( $security_dashboard_label ); ?>
	</a>
<?php endif; ?>
<div class="desc"><?php echo wp_kses_post( $retries_chart_desc ); ?></div>

