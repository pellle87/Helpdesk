<?php
/**
 * Om webbservern pekar på programmappen i stället för public/
 * (t.ex. https://server/helpdesk/) skickas besökaren vidare till public/.
 */
header('Location: public/', true, 302);
exit;
