<?php
/** Synthetic fixture theme, written for this repo. */
use \Magento\Framework\Component\ComponentRegistrar;

ComponentRegistrar::register(ComponentRegistrar::THEME, 'frontend/Acme/default', __DIR__);
