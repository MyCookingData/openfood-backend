# ☁️ OpenFood Backend — Cloud Functions & Firestore Security

Backend serverless Firebase pour OpenFood : gestion des transactions financières Stripe Connect, webhooks et notifications Push FCM.

## ⚡ Cloud Functions Déployées
1. `createOrderPaymentIntent` : Initialise le paiement Stripe avec méthode de capture manuelle et destination vers le compte Connect du restaurant.
2. `captureOrderPayment` : Déclenche la capture définitive des fonds lorsque le restaurateur valide la commande.
3. `cancelOrderPayment` : Libère l'empreinte bancaire sans débit en cas de refus ou annulation.
4. `onOrderUpdate` : Envoie automatiquement les notifications push FCM au client lors de chaque changement d'état de sa commande.

## 🛡️ Règles Firestore
- Fichier : `firestore.rules` (contrôle d'accès basé sur les rôles).
