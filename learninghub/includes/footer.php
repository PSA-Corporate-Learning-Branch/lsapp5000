    </main><!-- #content -->
<div id="bcgovfoot" class="bg-gov-blue flex-grow-1">
    <footer class="site-footer container-lg p-4">
        <div class="row">
            <div class="col-md-5">
                <h2 class="h5 gov-yellow">The LearningHUB</h2>
                <ul>
                    <li class="mb-1"><a href="https://learningcentre.gww.gov.bc.ca/learninghub/">Home</a></li>
                    <li class="mb-1"><a href="https://learningcentre.gww.gov.bc.ca/learninghub/about/">About</a></li>
                    <li class="mb-1"><a href="https://learningcentre.gww.gov.bc.ca/learninghub/what-is-corp-learning-framework/">Corporate Learning Framework</a></li>
                    <li class="mb-1"><a href="https://learningcentre.gww.gov.bc.ca/learninghub/corporate-learning-partners/">Corporate Learning Partners</a></li>
                    <li class="mb-1"><a href="https://learningcentre.gww.gov.bc.ca/learninghub/intake/">Intake for Corporate Learning</a></li>
                    <li class="mb-1"><a href="https://learningcentre.gww.gov.bc.ca/learninghub/filter/">All Courses</a></li>
                    <li class="mb-1"><a href="https://learningcentre.gww.gov.bc.ca/learninghub/foundational-corporate-learning/">Mandatory and Foundational Learning</a></li>
                    <li class="mb-1"><a href="https://learningcentre.gww.gov.bc.ca/learninghub/categories/">Course Categorization</a></li>
                    <li class="mb-1"><a href="https://learningcentre.gww.gov.bc.ca/learninghub/learning-systems/">Learning Platforms</a></li>
                </ul>
            </div>
            <div class="col-md-7">
                <h2 class="h5 gov-yellow">Contact</h2>
                <p>Have a question about corporate learning? <a href="https://sfs7.gov.bc.ca/affwebservices/public/saml2sso?SPID=urn:ca:bc:gov:customerportal:prod">Submit an AskMyHR service request</a> using the category "Learning Centre".</p>
                <p>Want to add a course to the LearningHUB catalogue? Visit the <a href="https://learningcentre.gww.gov.bc.ca/learninghub/intake/">Intake for Corporate Learning</a> page for more information.</p>
                <h2 class="h5 gov-yellow">Accommodations</h2>
                <p class="mb-0">If you have a question about the accessibility of any offering on the LearningHUB, or you would like to request an accommodation, please <a href="https://sfs7.gov.bc.ca/affwebservices/public/saml2sso?SPID=urn:ca:bc:gov:customerportal:prod">submit an AskMyHR service request</a> using the category "Learning Centre > Course Information".</p>
            </div>

        </div>
        <div class="site-info d-block mt-4">
            <div class="d-flex flex-column flex-lg-row justify-content-between border-top border-warning pt-1">
                <div class="me-3 my-3 flex-grow-1">
                    <p class="mb-0">The BC Public Service acknowledges the territories of First Nations around B.C. and is grateful to carry out our work on these lands. We acknowledge the rights, interests, priorities and concerns of all Indigenous Peoples (First Nations, M&eacute;tis and Inuit), respecting and acknowledging their distinct cultures, histories, rights, laws and governments.</p>
                </div>

                <img class="mx-auto mx-lg-0 mt-3 mb-2 mt-lg-auto" style="min-height: 50px; max-height: 100px;" src="https://learn.bcpublicservice.gov.bc.ca/common-components/where-ideas-work-whitetext.svg" height="100" width="380" alt="Where Ideas Work logo">
            </div>
            <div class="fs-6 d-block text-end border-top border-warning pt-1">
                 </div>
        </div>
    </footer>
</div>
<!-- Live region for htmx status announcements (people picker, etc.). -->
<div id="a11y-live" role="status" aria-live="polite" class="visually-hidden"></div>
<script src="<?= APP_BASE_PATH ?>/assets/vendor/htmx/htmx.min.js"></script>
<script src="<?= APP_BASE_PATH ?>/assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<!-- #108 people picker: enables the searchable combobox when learninghub adopts
     peoplePickerField(); harmless on pages that don't use it. -->
<link href="<?= APP_BASE_PATH ?>/assets/css/people-picker.css?v=<?= @filemtime(__DIR__ . '/../../assets/css/people-picker.css') ?: '0' ?>" rel="stylesheet">
<script src="<?= APP_BASE_PATH ?>/assets/js/people-picker.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/people-picker.js') ?: '0' ?>" defer></script>
</body>
</html>
