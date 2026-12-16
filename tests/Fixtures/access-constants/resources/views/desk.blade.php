<div>
    @can(\ConstantsFixture\Ability::Export->value)
        <a href="/desk/export">Export</a>
    @endcan
    <span>{{ auth()->user()->hasRole(\ConstantsFixture\Roles::ADMIN) ? 'Admin' : '' }}</span>
</div>
