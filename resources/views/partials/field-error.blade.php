@error($name)
<p class="form-error" id="{{ $id ?? $name.'-error' }}" role="alert">{{ $message }}</p>
@enderror
