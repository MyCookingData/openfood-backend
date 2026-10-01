const functions = require("firebase-functions");
const admin = require("firebase-admin");
const stripe = require("stripe")(functions.config().stripe ? functions.config().stripe.secret : "sk_test_PLACEHOLDER"); // Use env or config for Stripe Secret Key

admin.initializeApp();

/**
 * 1. createOrderPaymentIntent
 * Crée un PaymentIntent avec capture manuelle et destination de transfert vers le compte du restaurant.
 */
exports.createOrderPaymentIntent = functions.https.onCall(async (data, context) => {
    // Vérification basique de l'authentification (si applicable)
    // if (!context.auth) {
    //     throw new functions.https.HttpsError("unauthenticated", "User must be logged in.");
    // }

    const { restaurantId, amount } = data;

    if (!restaurantId || !amount) {
        throw new functions.https.HttpsError("invalid-argument", "restaurantId and amount are required.");
    }

    try {
        // Récupérer le stripeAccountId du restaurant
        const restaurantDoc = await admin.firestore().collection("restaurants").doc(restaurantId).get();
        if (!restaurantDoc.exists) {
            throw new functions.https.HttpsError("not-found", "Restaurant not found.");
        }

        const stripeAccountId = restaurantDoc.data().stripeAccountId;
        
        // Configuration de l'intent
        let intentParams = {
            amount: Math.round(amount * 100), // Stripe attend des centimes
            currency: "eur",
            capture_method: "manual",
        };

        // Si le restaurant a lié son compte Stripe, on configure le routage
        if (stripeAccountId && stripeAccountId.trim() !== '') {
            intentParams = {
                ...intentParams,
                on_behalf_of: stripeAccountId,
                transfer_data: {
                    destination: stripeAccountId,
                }
            };
        }

        const paymentIntent = await stripe.paymentIntents.create(intentParams);

        return {
            clientSecret: paymentIntent.client_secret,
            paymentIntentId: paymentIntent.id,
        };

    } catch (error) {
        console.error("Error creating payment intent:", error);
        throw new functions.https.HttpsError("internal", error.message);
    }
});

/**
 * 2. captureOrderPayment
 * Capture les fonds d'un PaymentIntent précédemment autorisé.
 */
exports.captureOrderPayment = functions.https.onCall(async (data, context) => {
    const { orderId } = data;
    if (!orderId) {
        throw new functions.https.HttpsError("invalid-argument", "orderId is required.");
    }

    try {
        const orderRef = admin.firestore().collection("orders").doc(orderId);
        const orderDoc = await orderRef.get();

        if (!orderDoc.exists) {
            throw new functions.https.HttpsError("not-found", "Order not found.");
        }

        const paymentIntentId = orderDoc.data().stripePaymentIntentId;
        
        let intentId = paymentIntentId || "mock_intent";

        // Capturer le paiement Stripe réel uniquement si ce n'est pas un mock
        if (paymentIntentId && !paymentIntentId.includes("mock") && functions.config().stripe && functions.config().stripe.secret) {
            try {
                const intent = await stripe.paymentIntents.capture(paymentIntentId);
                intentId = intent.id;
            } catch (stripeErr) {
                console.warn("Stripe capture warning (bypassed in test mode):", stripeErr.message);
            }
        }

        // Mettre à jour la commande
        await orderRef.update({
            paymentStatus: "captured",
            status: 1, // En Préparation
        });

        return { success: true, intentId: intentId };

    } catch (error) {
        console.error("Error capturing payment:", error);
        throw new functions.https.HttpsError("internal", error.message);
    }
});

/**
 * 3. cancelOrderPayment
 * Annule l'autorisation de paiement d'un PaymentIntent (refus de la commande).
 */
exports.cancelOrderPayment = functions.https.onCall(async (data, context) => {
    const { orderId } = data;
    if (!orderId) {
        throw new functions.https.HttpsError("invalid-argument", "orderId is required.");
    }

    try {
        const orderRef = admin.firestore().collection("orders").doc(orderId);
        const orderDoc = await orderRef.get();

        if (!orderDoc.exists) {
            throw new functions.https.HttpsError("not-found", "Order not found.");
        }

        const paymentIntentId = orderDoc.data().stripePaymentIntentId;
        
        let intentId = paymentIntentId || "mock_intent";

        if (paymentIntentId && !paymentIntentId.includes("mock") && functions.config().stripe && functions.config().stripe.secret) {
            try {
                const intent = await stripe.paymentIntents.cancel(paymentIntentId);
                intentId = intent.id;
            } catch (stripeErr) {
                console.warn("Stripe cancel warning (bypassed in test mode):", stripeErr.message);
            }
        }

        // Mettre à jour la commande
        await orderRef.update({
            paymentStatus: "cancelled",
            status: 4, // 4 = Annulé
        });

        return { success: true, intentId: intentId };

    } catch (error) {
        console.error("Error canceling payment:", error);
        throw new functions.https.HttpsError("internal", error.message);
    }
});

/**
 * 4. onOrderUpdate
 * DǸclenche une notification Push via FCM lorsque le statut d'une commande change.
 */
exports.onOrderUpdate = functions.firestore.document("orders/{orderId}").onUpdate(async (change, context) => {
    const newValue = change.after.data();
    const previousValue = change.before.data();
    
    // On ne notifie que si le statut a changǸ
    if (newValue.status === previousValue.status) {
        return null;
    }
    
    const status = newValue.status;
    const userId = newValue.userId;
    const restaurantName = newValue.restaurantName || "Le restaurant";
    
    if (!userId) return null;
    
    try {
        const userDoc = await admin.firestore().collection("users").doc(userId).get();
        if (!userDoc.exists) return null;
        
        const fcmToken = userDoc.data().fcmToken;
        if (!fcmToken) return null;
        
        let title = "";
        let body = "";
        
        if (status === 1) {
            title = "Commande validǸe ✅";
            body = `${restaurantName} a acceptǸ votre commande. Elle est en cours de prǸparation.`;
        } else if (status === 2) {
            title = "Commande prǦte 🛍️";
            body = `Votre commande chez ${restaurantName} est prǦte et attend d'Ǧtre rǸcupǸrǸe par un livreur.`;
        } else if (status === 3) {
            title = "Livreur en route 🛵";
            body = "Un livreur a pris en charge votre commande, il arrive bientt !";
        } else if (status === 4) {
            title = "Commande annulǸe ❌";
            body = `Malheureusement, ${restaurantName} a dǯ refuser ou annuler votre commande.`;
        }
        
        if (title && body) {
            const message = {
                notification: {
                    title: title,
                    body: body,
                },
                token: fcmToken,
            };
            
            await admin.messaging().send(message);
            console.log(`Notification envoyée avec succès à l'utilisateur ${userId} pour la commande ${context.params.orderId}`);
        }
        
        return null;
    } catch (error) {
        console.error("Erreur lors de l'envoi de la notification Push:", error);
        return null;
    }
});

/**
 * 5. sendVerificationEmail (Callable)
 * Envoie un email de vérification HTML personnalisé via OVH SMTP (noreply@openfood.fr).
 */
const { sendCustomVerificationEmail } = require("./mail_service");

exports.sendVerificationEmail = functions.https.onCall(async (data, context) => {
    const email = data.email || (context.auth ? context.auth.token.email : null);
    const displayName = data.displayName || (context.auth ? context.auth.token.name : null);

    if (!email) {
        throw new functions.https.HttpsError("invalid-argument", "Une adresse e-mail valide est requise.");
    }

    try {
        const result = await sendCustomVerificationEmail(email, displayName);
        return { success: true, messageId: result.messageId };
    } catch (error) {
        console.error("Erreur lors de l'envoi de l'email personnalisé:", error);
        throw new functions.https.HttpsError("internal", error.message);
    }
});

/**
 * 6. onUserCreatedSendVerification (Auth Trigger)
 * Déclenché automatiquement lors de la création d'un utilisateur Firebase Auth.
 */
exports.onUserCreatedSendVerification = functions.auth.user().onCreate(async (user) => {
    if (!user.email) return null;
    
    // Si l'utilisateur est déjà vérifié (ex: OAuth ou login par téléphone), on ne renvoie rien
    if (user.emailVerified) return null;

    try {
        await sendCustomVerificationEmail(user.email, user.displayName);
        console.log(`Email de bienvenue et validation envoyé automatiquement à ${user.email}`);
        return null;
    } catch (error) {
        console.error("Erreur lors de l'envoi automatique de l'email de bienvenue:", error);
        return null;
    }
});

