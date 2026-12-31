<?php defined('IMAGE_ANALYTICS') || exit; ?>
<dialog id="crop-dialog" aria-labelledby="crop-title" aria-describedby="crop-help">
    <h2 id="crop-title">Crop image</h2>
    <p id="crop-help" class="hint">Drag over the image or enter pixel coordinates. Only the preview will be prepared for upload.</p>
    <div class="crop-layout">
        <div>
            <canvas id="crop-source" aria-label="Drag to select a crop. Use the pixel fields for keyboard control."></canvas>
            <div class="crop-fields">
                <?php foreach (['x' => 'Left', 'y' => 'Top', 'w' => 'Width', 'h' => 'Height'] as $key => $label): ?>
                    <label><?= $label ?> (px)<input type="number" id="crop-<?= $key ?>" step="1" required></label>
                <?php endforeach ?>
            </div>
        </div>
        <div>
            <h3>Crop preview</h3>
            <canvas id="crop-preview" aria-label="Pixels selected for upload"></canvas>
            <p class="hint" id="crop-size"></p>
        </div>
    </div>
    <p class="error" id="crop-error" role="alert"></p>
    <div class="actions">
        <button type="button" id="confirm-crop">Use this crop</button>
        <button type="button" id="retake-screenshot" class="outline">Retake screenshot</button>
        <button type="button" id="cancel-crop" class="outline">Cancel</button>
    </div>
</dialog>
