<div class="form-group mb-3">
    <label for="subtitle" class="font-weight-bold"><?php echo app('translator')->get('Short Event Summary'); ?></label>
    <input id="subtitle" name="subtitle" class="form-control" maxlength="255" value="<?php echo e(old('subtitle', isset($event) ? $event->subtitle : '')); ?>">
</div>
<div class="form-group mb-3">
    <label class="font-weight-bold"><?php echo app('translator')->get('Featured Artists or Speakers'); ?></label>
    <p class="text-muted"><?php echo app('translator')->get('Add names and optional portrait image links. Leave unused rows empty.'); ?></p>
    <?php
        $artists = old('lineup', isset($event) ? ($event->lineup ?? []) : []);
        $artistRows = min(30, max(6, count($artists) + 2));
    ?>
    <?php for($artistIndex = 0; $artistIndex < $artistRows; $artistIndex++): ?>
        <div class="row mb-2">
            <div class="col-md-6">
                <input name="lineup[<?php echo e($artistIndex); ?>][name]" class="form-control" maxlength="100" aria-label="<?php echo app('translator')->get('Artist or speaker name'); ?>" placeholder="<?php echo app('translator')->get('Name'); ?>" value="<?php echo e($artists[$artistIndex]['name'] ?? ''); ?>">
            </div>
            <div class="col-md-6">
                <input type="url" name="lineup[<?php echo e($artistIndex); ?>][image_url]" class="form-control" maxlength="2048" aria-label="<?php echo app('translator')->get('Portrait image link'); ?>" placeholder="https://example.com/portrait.jpg" value="<?php echo e($artists[$artistIndex]['image_url'] ?? ''); ?>">
            </div>
        </div>
    <?php endfor; ?>
</div>
<?php /**PATH C:\Users\HP\PhpstormProjects\webitechng\resources\views/admin/event/mobile_metadata.blade.php ENDPATH**/ ?>