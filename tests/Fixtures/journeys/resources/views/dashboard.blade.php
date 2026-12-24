<h1>Dashboard</h1>
<div id="open-bins"></div>
<script>
    fetch('{{ route('bins.summary') }}').then(r => r.json());
</script>
