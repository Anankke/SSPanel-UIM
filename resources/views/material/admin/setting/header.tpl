{include file='admin/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">{$title}</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <nav class="tab-nav margin-top-no">
                            <ul class="nav nav-list">
                                {foreach $tabs as $tab => $name}
                                    <li{if $name@first} class="active"{/if}>
                                        <a data-toggle="tab" href="#{$tab}">{$name}</a>
                                    </li>
                                {/foreach}
                            </ul>
                        </nav>
                        <div class="tab-content">
