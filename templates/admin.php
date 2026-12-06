<?php
/** @var array $settings */
/** @var string $saveUrl */
/** @var string $resetUrl */
script('federatedstream', 'admin');
style('federatedstream', 'admin');
?>
<div id="federatedstream-admin" class="section" data-save-url="<?php p($saveUrl); ?>" data-reset-url="<?php p($resetUrl); ?>">
    <h2><?php p($l->t('FederatedStream')); ?></h2>
    <p><?php p($l->t('Improve file transfers when working with folders shared from another Nextcloud server.')); ?></p>

    <form id="federatedstream-form">
        <section class="federatedstream-card" aria-labelledby="federatedstream-main-heading">
            <h3 id="federatedstream-main-heading"><?php p($l->t('Federated file transfers')); ?></h3>
            <div class="federatedstream-setting">
                <label for="federatedstream-streaming">
                    <input id="federatedstream-streaming" type="checkbox" name="streamingEnabled" value="1" <?php if ($settings['streaming_enabled']): ?>checked="checked"<?php endif; ?>>
                    <strong><?php p($l->t('Enable streaming for compatible federated files')); ?></strong>
                </label>
                <p class="federatedstream-help"><?php p($l->t('This enables progressive delivery of compatible downloads in incoming shared folders. Other files continue to use Nextcloud’s normal handling.')); ?></p>
            </div>

            <div class="federatedstream-setting">
                <label for="federatedstream-document-filter">
                    <input id="federatedstream-document-filter" type="checkbox" name="documentFilterEnabled" value="1" <?php if ($settings['document_filter_enabled']): ?>checked="checked"<?php endif; ?>>
                    <strong><?php p($l->t('Exclude office documents from streaming')); ?></strong>
                </label>
                <p class="federatedstream-help"><?php p($l->t('When enabled, office and document formats stay on Nextcloud’s normal path. This option is off by default.')); ?></p>
                <div id="federatedstream-document-options" class="federatedstream-subsetting" <?php if (!$settings['document_filter_enabled']): ?>hidden<?php endif; ?>>
                    <label for="federatedstream-extensions"><?php p($l->t('File extensions to exclude')); ?></label>
                    <textarea id="federatedstream-extensions" name="excludedExtensions" rows="7" class="federatedstream-extensions"><?php p(implode("\n", $settings['excluded_extensions'])); ?></textarea>
                    <p class="federatedstream-help"><?php p($l->t('Enter one extension per line, with or without the leading dot. Matching is not case-sensitive.')); ?></p>
                    <button type="button" id="federatedstream-reset"><?php p($l->t('Restore recommended extensions')); ?></button>
                </div>
            </div>
        </section>

        <section class="federatedstream-card" aria-labelledby="federatedstream-upload-heading">
            <h3 id="federatedstream-upload-heading"><?php p($l->t('Upload optimisation')); ?></h3>
            <div class="federatedstream-setting">
                <label for="federatedstream-upload">
                    <input id="federatedstream-upload" type="checkbox" name="uploadStreamingEnabled" value="1" <?php if ($settings['upload_streaming_enabled']): ?>checked="checked"<?php endif; ?>>
                    <strong><?php p($l->t('Enable direct PUT uploads to shared folders')); ?></strong>
                </label>
                <p class="federatedstream-help"><?php p($l->t('Compatible, non-chunked uploads are streamed directly to the shared storage without an additional full staging copy in the Nextcloud files area.')); ?></p>
                <p class="federatedstream-help"><?php p($l->t('Uploads split into multiple parts by Nextcloud are not covered by this option and continue to use the standard Nextcloud process.')); ?></p>
            </div>
        </section>

        <details class="federatedstream-advanced">
            <summary><?php p($l->t('Advanced settings')); ?></summary>
            <section class="federatedstream-card">
                <h3><?php p($l->t('Transfer limits')); ?></h3>
                <div class="federatedstream-grid">
                    <label for="federatedstream-buffer"><?php p($l->t('Memory buffer (MiB)')) ?>
                        <input id="federatedstream-buffer" type="number" name="bufferMiB" min="1" max="16" value="<?php p((string)$settings['buffer_mib']); ?>">
                    </label>
                    <label for="federatedstream-connect-timeout"><?php p($l->t('Connection timeout (seconds)')) ?>
                        <input id="federatedstream-connect-timeout" type="number" name="connectTimeout" min="1" max="120" value="<?php p((string)$settings['connect_timeout']); ?>">
                    </label>
                    <label for="federatedstream-read-timeout"><?php p($l->t('Download inactivity timeout (seconds)')) ?>
                        <input id="federatedstream-read-timeout" type="number" name="readTimeout" min="1" max="3600" value="<?php p((string)$settings['read_timeout']); ?>">
                    </label>
                    <label for="federatedstream-upload-timeout"><?php p($l->t('Upload inactivity timeout (seconds)')) ?>
                        <input id="federatedstream-upload-timeout" type="number" name="uploadIdleTimeout" min="30" max="900" value="<?php p((string)$settings['upload_idle_timeout']); ?>">
                    </label>
                </div>
                <p class="federatedstream-help"><?php p($l->t('The inactivity timeout stops a transfer when data has stopped flowing for too long. It is not a maximum total transfer duration.')); ?></p>
            </section>

            <section class="federatedstream-card">
                <h3><?php p($l->t('Large folder downloads')); ?></h3>
                <label for="federatedstream-folder-protection">
                    <input id="federatedstream-folder-protection" type="checkbox" name="federatedFolderDownloadProtectionEnabled" value="1" <?php if ($settings['federated_folder_download_protection_enabled']): ?>checked="checked"<?php endif; ?>>
                    <?php p($l->t('Block folder downloads above a size limit')); ?>
                </label>
                <label for="federatedstream-folder-limit"><?php p($l->t('Maximum archive size (MiB)')) ?>
                    <input id="federatedstream-folder-limit" type="number" name="federatedFolderDownloadLimitMiB" min="1" max="1048576" value="<?php p((string)$settings['federated_folder_download_limit_mib']); ?>">
                </label>
            </section>

            <section class="federatedstream-card">
                <h3><?php p($l->t('Diagnostics')); ?></h3>
                <label for="federatedstream-diagnostics">
                    <input id="federatedstream-diagnostics" type="checkbox" name="diagnosticsEnabled" value="1" <?php if ($settings['diagnostics_enabled']): ?>checked="checked"<?php endif; ?>>
                    <?php p($l->t('Enable detailed diagnostic logging')); ?>
                </label>
            </section>
        </details>

        <p class="federatedstream-actions">
            <button type="submit" class="primary"><?php p($l->t('Save settings')); ?></button>
            <span id="federatedstream-result" role="status" aria-live="polite"></span>
        </p>
    </form>

    <p class="federatedstream-note"><?php p($l->t('Compatibility: Nextcloud Server 35.x. Test the app after every major Nextcloud upgrade. The app avoids its own full-file staging copy, but PHP, the web server or antivirus software may still use temporary storage.')); ?></p>
</div>
