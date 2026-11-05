=== Social-Zeal Logicom Bridge — Test Preview ===
Contributors: social-zeal
Requires at least: 6.2
Requires PHP: 8.3
Stable tag: 0.1.0-preview.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Ανεξάρτητη γέφυρα Logicom, Demo / Staging μόνο.

== Installation ==
Ανεβάστε το ZIP του αντίστοιχου πελάτη σε ξεχωριστό δοκιμαστικό WordPress.
Ενεργοποιήστε και ανοίξτε SOCIAL-ZEAL.GR > Logicom.
Αρχικές ρυθμίσεις: Demo / χειροκίνητα. Πατήστε Δημιουργία / Ενημέρωση XML.
Απαιτούνται OpenSSL, XMLWriter και XMLReader.

== License ==
Το license.json είναι υπογεγραμμένο και ισχύει μόνο για τα ακριβή domains του.
Έλεγχος και στοιχεία άδειας στην καρτέλα Ρυθμίσεις.
Νέα άδεια εκδίδεται από SOCIAL-ZEAL.GR, με αντικατάσταση license.json ή ZIP.
Η Preview δεν είναι κωδικοποιημένη με ionCube και δεν διαθέτει online activation.

== XML ==
uploads/XMLs/logicom/logicom.xml — σταθερό URL.
XPath /root/item. Συνθετικά δεδομένα στο Demo. Έως 10 προηγούμενα XML.
Δοκιμαστικό XML με environment και test_data attributes. Όχι για ενεργό importer.
Δεν εγκαθιστά δεδομένα WooCommerce και δεν αποστέλλει παραγγελίες.

== Staging API ==
Πειραματική υλοποίηση GenerateAccessToken / GetProducts.
Απαιτούνται ενεργοποίηση λογαριασμού, IP whitelist και επιβεβαίωση AES profile/IV.
Δεν έχει δοκιμαστεί με πραγματικά Logicom credentials. Δεν υπάρχει production API.

== Data retention ==
Η απενεργοποίηση σταματά προγραμματισμούς και διατηρεί δεδομένα / XML.
Η διαγραφή του plugin δεν διαγράφει options, logs, ιστορικό ή εξαγμένα XML.
