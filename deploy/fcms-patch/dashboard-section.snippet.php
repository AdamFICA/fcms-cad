<?php
/**
 * Add this section on the FCMS dashboard, directly after the Tism-steps section
 * (section 6). Not applied yet.
 *
 * Also put FCMS_CAD_SSO_SECRET into the FCMS container environment, matching
 * ~/dev/fcms-cad/.env, and copy cad-open.php plus config/cad_sso.php into FCMS.
 */
?>
        <section class="dash-section dash-section-cad">
        <h4 class="dash-section-title">7. SolidCraft CAD</h4>
        <ul class="quick-links">
            <li>
                <a href="cad-open.php"><strong>Open SolidCraft CAD</strong></a>
                <?= fcms_help_aside('parametric CAD; signs you in from this FCMS login') ?>
            </li>
        </ul>
        </section>
