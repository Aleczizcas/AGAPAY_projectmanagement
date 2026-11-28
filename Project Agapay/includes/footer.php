    </main>

    <footer class="app-footer">
      <div style="max-width:92ch">
        <strong>Supplemental monitoring tool.</strong> Incident verification, severity assessment,
        prioritization, and responder dispatch remain the responsibility of authorized Biñan City CDRRMO personnel.
        AGAPAY reports are presented as received from the field; they are not automatically classified or dispatched.
      </div>
      <div class="mono" style="white-space:nowrap">
        AGAPAY v1.0 · ESP32-S3<br>
        Biñan City, Laguna · PHT (UTC+8)
      </div>
    </footer>
  </div>
</div>

<?php if (!empty($useToastStack)): ?>
<div class="toast-stack" id="toastStack" aria-live="polite"></div>
<?php endif; ?>

<script src="./assets/js/app.js"></script>
<?php if (!empty($pageScripts)): foreach ((array) $pageScripts as $script): ?>
<script src="<?= e($script) ?>"></script>
<?php endforeach; endif; ?>
</body>
</html>
