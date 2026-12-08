<?php
/** Base controller for the plugin's staff pages: staff login required. */
class NomiraxController extends AppController
{
    public function preAction()
    {
        $this->structure->setDefaultView(APPDIR);
        parent::preAction();
        $this->requireLogin();
        $this->view->view = 'default';
        $this->orig_structure_view = $this->structure->view;
        $this->structure->view = 'default';
        Language::loadLang('nomirax_plugin', null, PLUGINDIR . 'nomirax' . DS . 'language' . DS);
    }
}
