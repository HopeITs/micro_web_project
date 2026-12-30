{{--
    X17.5 the frame of a "data of the papers" page: the head, one section per paper (one open at a time, the list with its signs beside them),
    and in the slot one plain form per paper, each with its own section and save bar:
    <form class="fm-with-bar" data-with-section="paper-x" …> <x-form.section id="paper-x">…</x-form.section> <x-form.bar>…</x-form.bar> </form>
    The forms post to their own address with #paper-x, so the answer opens the same paper again (the browser keeps the #).
    :steps as x-form.steps · :note the sentence that says where the values come from · :readOnly the sentence for a reader, else null.
--}}
@props(['title', 'projectId', 'steps', 'note', 'readOnly' => null])
<x-layouts.hc :title="$title">
    <div class="hc-pf fm">
        <x-hc.back bare :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $projectId])" :label="__('papers.back')"/>
        <x-form.head :title="$title" :project="$projectId"/>
        {{ $before ?? '' }}
        <p class="fm-note"><x-hc.icon name="info" :size="18"/> {{ $note }}</p>
        @if($readOnly)<p class="fm-note"><x-hc.icon name="eye" :size="18"/> {{ $readOnly }}</p>@endif
        {{-- A refused save comes back with what was typed: it is not saved, and the first wrong field is shown. --}}
        <div class="fm-form" x-data="formPage()" @if($errors->any()) x-init="touched = true; $nextTick(() => firstError())" @endif>
            <div class="fm-body">
                <x-form.steps :steps="$steps" :label="__('forms.page.papers')"/>
                <div class="fm-main">
                    @if(session('status'))<x-hc.alert type="success">{{ session('status') }}</x-hc.alert>@endif
                    @if($errors->any())<x-form.errors :count="count($errors->all())"/>@endif
                    {{ $slot }}
                    <x-form.pager/>
                </div>
            </div>
        </div>
    </div>
</x-layouts.hc>
