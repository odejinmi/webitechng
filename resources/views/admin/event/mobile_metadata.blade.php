<div class="form-group mb-3">
    <label for="subtitle" class="font-weight-bold">@lang('Short Event Summary')</label>
    <input id="subtitle" name="subtitle" class="form-control" maxlength="255" value="{{ old('subtitle', isset($event) ? $event->subtitle : '') }}">
</div>
<div class="form-group mb-3">
    <label class="font-weight-bold">@lang('Featured Artists or Speakers')</label>
    <p class="text-muted">@lang('Add names and optional portrait image links. Leave unused rows empty.')</p>
    @php
        $artists = old('lineup', isset($event) ? ($event->lineup ?? []) : []);
        $artistRows = min(30, max(6, count($artists) + 2));
    @endphp
    @for ($artistIndex = 0; $artistIndex < $artistRows; $artistIndex++)
        <div class="row mb-2">
            <div class="col-md-6">
                <input name="lineup[{{ $artistIndex }}][name]" class="form-control" maxlength="100" aria-label="@lang('Artist or speaker name')" placeholder="@lang('Name')" value="{{ $artists[$artistIndex]['name'] ?? '' }}">
            </div>
            <div class="col-md-6">
                <input type="url" name="lineup[{{ $artistIndex }}][image_url]" class="form-control" maxlength="2048" aria-label="@lang('Portrait image link')" placeholder="https://example.com/portrait.jpg" value="{{ $artists[$artistIndex]['image_url'] ?? '' }}">
            </div>
        </div>
    @endfor
</div>
