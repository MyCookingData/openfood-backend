const functions = require("firebase-functions");
const admin = require("firebase-admin");
const stripe = require("stripe")(functions.config().stripe ? functions.config().stripe.secret : (process.env.STRIPE_SECRET_KEY || "sk_test_PLACEHOLDER"));
const { sendCustomVerificationEmail } = require("./mail_service");

admin.initializeApp();

/**
 * 1. createOrderPaymentIntent
 * Crée un PaymentIntent avec capture manuelle et destination de transfert vers le compte du restaurant.
 * Requiert une session authentifiée.
 */
exports.createOrderPaymentIntent = functions.https.onCall(async (data, context) => {
    if (!context.auth) {
        throw new functions.https.HttpsError("unauthenticated", "Vous devez être connecté pour initier un paiement.");
    }

    const {
        restaurantId,
        amount,
        restaurantAmount,
        subtotalAmount,
        deliveryFee,
        discountAmount,
        promoCodeId,
        promoFundedBy: inputPromoFundedBy,
        promoTarget: inputPromoTarget,
    } = data;

    if (!restaurantId || typeof amount !== "number" || amount <= 0 || amount > 10000) {
        throw new functions.https.HttpsError("invalid-argument", "restaurantId et un montant valide sont requis.");
    }

    try {
        // Récupérer le stripeAccountId et la règle de partage des frais du restaurant
        const restaurantDoc = await admin.firestore().collection("restaurants").doc(restaurantId).get();
        if (!restaurantDoc.exists) {
            throw new functions.https.HttpsError("not-found", "Restaurant non trouvé.");
        }

        const restoData = restaurantDoc.data() || {};
        const rawStripeAccountId = restoData.stripeAccountId;
        const stripeAccountId = typeof rawStripeAccountId === "string" ? rawStripeAccountId.trim() : "";
        const isValidConnectId = /^acct_[A-Za-z0-9]+$/.test(stripeAccountId);
        const amountInCents = Math.round(amount * 100);
        const safeTotal = amountInCents / 100;

        const round2 = (v) => Math.round(v * 100) / 100;
        const rawMode = typeof restoData.feeShareMode === "string" ? restoData.feeShareMode.trim() : "";
        const feeShareMode = ["food_only", "commission", "full_total"].includes(rawMode) ? rawMode : "commission";
        const rawStripeMode = typeof restoData.stripeFeeMode === "string" ? restoData.stripeFeeMode.trim() : "";
        const stripeFeeMode = ["platform", "split_50", "restaurant"].includes(rawStripeMode) ? rawStripeMode : "platform";
        const commPercent = (typeof restoData.platformCommissionPercent === "number" && Number.isFinite(restoData.platformCommissionPercent))
            ? Math.max(0, Math.min(100, restoData.platformCommissionPercent))
            : 22;
        const commFixed = (typeof restoData.platformCommissionFixed === "number" && Number.isFinite(restoData.platformCommissionFixed))
            ? Math.max(0, round2(restoData.platformCommissionFixed))
            : 0;
        const restoDelivery = restoData.restaurantReceivesDeliveryFee === true;

        let promoTarget = typeof inputPromoTarget === "string" ? inputPromoTarget.trim() : "";
        let promoFundedBy = typeof inputPromoFundedBy === "string" ? inputPromoFundedBy.trim() : "";
        const cleanPromoId = typeof promoCodeId === "string" ? promoCodeId.trim() : "";
        if (cleanPromoId) {
            try {
                const promoDoc = await admin.firestore().collection("promo_codes").doc(cleanPromoId).get();
                if (promoDoc.exists) {
                    const promoData = promoDoc.data() || {};
                    if (typeof promoData.discountTarget === "string" && promoData.discountTarget.trim()) {
                        promoTarget = promoData.discountTarget.trim();
                    }
                    if (typeof promoData.fundedBy === "string" && promoData.fundedBy.trim()) {
                        promoFundedBy = promoData.fundedBy.trim();
                    }
                }
            } catch (_) {}
        }

        const isDeliveryPromo = promoTarget === "delivery_fee";
        if (isDeliveryPromo) {
            promoFundedBy = "openfood";
        } else if (!["openfood", "shared", "restaurant"].includes(promoFundedBy)) {
            promoFundedBy = "shared";
        }

        const safeDiscount = (typeof discountAmount === "number" && Number.isFinite(discountAmount))
            ? Math.max(0, round2(discountAmount))
            : 0;
        const hasExplicitSubtotal = typeof subtotalAmount === "number" && Number.isFinite(subtotalAmount) && subtotalAmount > 0;
        const hasExplicitFoodAmount = typeof restaurantAmount === "number" && Number.isFinite(restaurantAmount);

        let foodGrossAmount;
        let foodAmount;
        if (hasExplicitSubtotal) {
            foodGrossAmount = Math.max(0, round2(subtotalAmount));
            const foodNetDiscount = isDeliveryPromo ? 0 : Math.min(foodGrossAmount, safeDiscount);
            foodAmount = Math.max(0, round2(foodGrossAmount - foodNetDiscount));
        } else if (hasExplicitFoodAmount) {
            foodAmount = Math.max(0, Math.min(safeTotal, round2(restaurantAmount)));
            foodGrossAmount = isDeliveryPromo ? foodAmount : round2(foodAmount + safeDiscount);
        } else {
            foodAmount = safeTotal;
            foodGrossAmount = isDeliveryPromo ? safeTotal : round2(safeTotal + safeDiscount);
        }

        const safeDeliveryFee = (typeof deliveryFee === "number" && Number.isFinite(deliveryFee))
            ? Math.max(0, round2(deliveryFee))
            : 0;

        const estimatedStripeFee = Math.min(safeTotal, round2((safeTotal * 0.015) + 0.25));
        const restaurantStripeFee = stripeFeeMode === "split_50"
            ? round2(estimatedStripeFee * 0.5)
            : (stripeFeeMode === "restaurant" ? estimatedStripeFee : 0);

        const deliveryToRestaurant = restoDelivery ? safeDeliveryFee : 0;
        let commissionEur = 0;
        let baseRestaurant = safeTotal;
        if (feeShareMode !== "full_total") {
            if (promoFundedBy === "openfood" && safeDiscount > 0) {
                commissionEur = feeShareMode === "commission"
                    ? round2((foodGrossAmount * (commPercent / 100)) + commFixed)
                    : 0;
                baseRestaurant = Math.max(0, foodGrossAmount - commissionEur) + deliveryToRestaurant;
            } else if (promoFundedBy === "restaurant" && safeDiscount > 0) {
                commissionEur = feeShareMode === "commission"
                    ? round2((foodGrossAmount * (commPercent / 100)) + commFixed)
                    : 0;
                baseRestaurant = Math.max(0, foodGrossAmount - commissionEur - safeDiscount) + deliveryToRestaurant;
            } else {
                commissionEur = feeShareMode === "commission"
                    ? round2((foodAmount * (commPercent / 100)) + commFixed)
                    : 0;
                baseRestaurant = Math.max(0, foodAmount - commissionEur) + deliveryToRestaurant;
            }
        }

        const restaurantTransferEur = promoFundedBy === "openfood"
            ? Math.max(0, round2(baseRestaurant - restaurantStripeFee))
            : Math.max(0, Math.min(safeTotal, round2(baseRestaurant - restaurantStripeFee)));
        const restaurantCents = promoFundedBy === "openfood"
            ? Math.max(0, Math.round(restaurantTransferEur * 100))
            : Math.max(0, Math.min(amountInCents, Math.round(restaurantTransferEur * 100)));
        const driverDeliveryFeeCents = restoDelivery ? 0 : Math.max(0, Math.round(safeDeliveryFee * 100));
        const rawPlatformShareCents = amountInCents - restaurantCents - driverDeliveryFeeCents;
        const platformShareCents = promoFundedBy === "openfood"
            ? rawPlatformShareCents
            : Math.max(0, rawPlatformShareCents);
        const requiresPlatformBalanceFunding = (restaurantCents + driverDeliveryFeeCents) > amountInCents;
        const commissionCents = Math.round(commissionEur * 100);
        const restaurantStripeFeeCents = Math.round(restaurantStripeFee * 100);

        // Separate Charges and Transfers : le paiement reste sur la plateforme OpenFood ;
        // les virements livreur (livraison) et restaurant (J+5) sont effectués séparément.
        const intentParams = {
            amount: amountInCents, // Stripe attend des centimes
            currency: "eur",
            capture_method: "manual",
            metadata: {
                userId: context.auth.uid,
                restaurantId: restaurantId,
                connectMode: "separate_charges_and_transfers",
                feeShareMode: feeShareMode,
                stripeFeeMode: stripeFeeMode,
                foodGrossAmountCents: String(Math.round(foodGrossAmount * 100)),
                foodAmountCents: String(Math.round(foodAmount * 100)),
                discountCents: String(Math.round(safeDiscount * 100)),
                promoFundedBy: promoFundedBy,
                commissionCents: String(commissionCents),
                restaurantStripeFeeCents: String(restaurantStripeFeeCents),
                restaurantAmountCents: String(restaurantCents),
                driverDeliveryFeeCents: String(driverDeliveryFeeCents),
                platformShareCents: String(platformShareCents),
                requiresPlatformBalanceFunding: requiresPlatformBalanceFunding ? "true" : "false",
            },
        };

        if (cleanPromoId) {
            intentParams.metadata.promoCodeId = cleanPromoId;
        }
        if (promoTarget) {
            intentParams.metadata.promoTarget = promoTarget;
        }
        if (isValidConnectId) {
            intentParams.metadata.restaurantStripeAccountId = stripeAccountId;
        }
        if (!hasExplicitFoodAmount && !hasExplicitSubtotal) {
            intentParams.metadata.legacySplitFallback = "true";
        }

        const paymentIntent = await stripe.paymentIntents.create(intentParams);

        return {
            clientSecret: paymentIntent.client_secret,
            paymentIntentId: paymentIntent.id,
            connectMode: "separate_charges_and_transfers",
            routedToRestaurant: false,
            restaurantTransferScheduled: Boolean(isValidConnectId && restaurantCents > 0),
            restaurantStripeAccountId: isValidConnectId ? stripeAccountId : null,
            restaurantAmountCents: restaurantCents,
            driverDeliveryFeeCents: driverDeliveryFeeCents,
            platformShareCents: platformShareCents,
            promoFundedBy: promoFundedBy,
            promoTarget: promoTarget,
            requiresPlatformBalanceFunding: requiresPlatformBalanceFunding,
            platformShareCents: platformShareCents,
            feeShareMode: feeShareMode,
        };

    } catch (error) {
        console.error("Error creating payment intent:", error);
        throw new functions.https.HttpsError("internal", error.message);
    }
});

/**
 * Helper de vérification d'autorisation pour une commande
 */
async function verifyOrderPermission(callerUid, callerToken, orderData, allowClient = false) {
    // 1. Vérification Admin
    const userDoc = await admin.firestore().collection("users").doc(callerUid).get();
    const userData = userDoc.exists ? userDoc.data() : {};
    if (userData.role === "admin" || (callerToken && callerToken.role === "admin")) {
        return { authorized: true, role: "admin" };
    }

    // 2. Vérification Client (pour annulation)
    if (allowClient && orderData.userId === callerUid) {
        return { authorized: true, role: "client" };
    }

    // 3. Vérification Restaurant
    if (userData.restaurantId && userData.restaurantId === orderData.restaurantId) {
        return { authorized: true, role: "restaurateur" };
    }

    if (orderData.restaurantId) {
        const restoDoc = await admin.firestore().collection("restaurants").doc(orderData.restaurantId).get();
        if (restoDoc.exists) {
            const restoData = restoDoc.data();
            if (restoData.ownerId === callerUid || restoData.userId === callerUid) {
                return { authorized: true, role: "restaurateur" };
            }
        }
    }

    return { authorized: false };
}

/**
 * 2. captureOrderPayment
 * Capture les fonds d'un PaymentIntent précédemment autorisé.
 * Requiert une authentification et les droits admin ou restaurateur concerné.
 */
exports.captureOrderPayment = functions.https.onCall(async (data, context) => {
    if (!context.auth) {
        throw new functions.https.HttpsError("unauthenticated", "Vous devez être connecté pour effectuer cette action.");
    }

    const { orderId } = data;
    if (!orderId) {
        throw new functions.https.HttpsError("invalid-argument", "orderId est requis.");
    }

    try {
        const orderRef = admin.firestore().collection("orders").doc(orderId);
        const orderDoc = await orderRef.get();

        if (!orderDoc.exists) {
            throw new functions.https.HttpsError("not-found", "Commande non trouvée.");
        }

        const orderData = orderDoc.data();
        const authCheck = await verifyOrderPermission(context.auth.uid, context.auth.token, orderData, false);
        if (!authCheck.authorized) {
            throw new functions.https.HttpsError("permission-denied", "Vous n'avez pas l'autorisation de valider le paiement de cette commande.");
        }

        const paymentIntentId = orderData.stripePaymentIntentId;
        if (!paymentIntentId) {
            throw new functions.https.HttpsError("failed-precondition", "Aucun identifiant de paiement Stripe associé à cette commande.");
        }

        // Capturer le paiement sur Stripe
        const intent = await stripe.paymentIntents.capture(paymentIntentId);

        // Mettre à jour la commande une fois la capture confirmée
        await orderRef.update({
            paymentStatus: "captured",
            status: 1, // En Préparation
        });

        return { success: true, intentId: intent.id };

    } catch (error) {
        console.error("Error capturing payment:", error);
        throw new functions.https.HttpsError("internal", error.message);
    }
});

/**
 * 3. cancelOrderPayment
 * Annule l'autorisation de paiement d'un PaymentIntent (refus ou annulation de commande).
 * Requiert une authentification et les droits associés (Admin, Restaurateur ou Client).
 */
exports.cancelOrderPayment = functions.https.onCall(async (data, context) => {
    if (!context.auth) {
        throw new functions.https.HttpsError("unauthenticated", "Vous devez être connecté pour effectuer cette action.");
    }

    const { orderId } = data;
    if (!orderId) {
        throw new functions.https.HttpsError("invalid-argument", "orderId est requis.");
    }

    try {
        const orderRef = admin.firestore().collection("orders").doc(orderId);
        const orderDoc = await orderRef.get();

        if (!orderDoc.exists) {
            throw new functions.https.HttpsError("not-found", "Commande non trouvée.");
        }

        const orderData = orderDoc.data();
        const authCheck = await verifyOrderPermission(context.auth.uid, context.auth.token, orderData, true);
        if (!authCheck.authorized) {
            throw new functions.https.HttpsError("permission-denied", "Vous n'avez pas l'autorisation d'annuler cette commande.");
        }

        const paymentIntentId = orderData.stripePaymentIntentId;
        if (!paymentIntentId) {
            throw new functions.https.HttpsError("failed-precondition", "Aucun identifiant de paiement Stripe associé à cette commande.");
        }

        // Annuler le paiement sur Stripe
        const intent = await stripe.paymentIntents.cancel(paymentIntentId);

        // Mettre à jour la commande
        await orderRef.update({
            paymentStatus: "cancelled",
            status: 4, // 4 = Annulé
        });

        return { success: true, intentId: intent.id };

    } catch (error) {
        console.error("Error canceling payment:", error);
        throw new functions.https.HttpsError("internal", error.message);
    }
});

/**
 * 4. onOrderUpdate
 * Déclenche une notification Push via FCM lorsque le statut d'une commande change.
 */
exports.onOrderUpdate = functions.firestore.document("orders/{orderId}").onUpdate(async (change, context) => {
    const newValue = change.after.data();
    const previousValue = change.before.data();
    
    // On ne notifie que si le statut a changé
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
            title = "Commande validée ✅";
            body = `${restaurantName} a accepté votre commande. Elle est en cours de préparation.`;
        } else if (status === 2) {
            title = "Commande prête 🛍️";
            body = `Votre commande chez ${restaurantName} est prête et attend d'être récupérée par un livreur.`;
        } else if (status === 3) {
            title = "Livreur en route 🛵";
            body = "Un livreur a pris en charge votre commande, il arrive bientôt !";
        } else if (status === 4) {
            title = "Commande annulée ❌";
            body = `Malheureusement, ${restaurantName} a dû refuser ou annuler votre commande.`;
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
 * Requiert une authentification utilisateur pour éviter le spam.
 */
exports.sendVerificationEmail = functions.https.onCall(async (data, context) => {
    if (!context.auth || !context.auth.token || !context.auth.token.email) {
        throw new functions.https.HttpsError("unauthenticated", "Vous devez être connecté pour demander l'envoi d'un e-mail de validation.");
    }

    const email = context.auth.token.email;
    const displayName = context.auth.token.name || data.displayName;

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

/**
 * 7. deleteUserAccount (Callable Admin)
 * Supprime un compte utilisateur dans Firebase Authentication ET dans Firestore `users/{uid}`.
 */
exports.deleteUserAccount = functions.https.onCall(async (data, context) => {
    if (!context.auth) {
        throw new functions.https.HttpsError("unauthenticated", "Authentification requise.");
    }

    const callerUid = context.auth.uid;
    const callerDoc = await admin.firestore().collection("users").doc(callerUid).get();
    const callerRole = String((callerDoc.exists && callerDoc.data()?.role) || "").toLowerCase();
    if (callerRole !== "admin" && context.auth.token?.role !== "admin") {
        throw new functions.https.HttpsError("permission-denied", "Action réservée aux administrateurs.");
    }

    const targetUid = typeof data?.uid === "string" ? data.uid.trim() : "";
    let email = typeof data?.email === "string" ? data.email.trim() : "";
    if (!targetUid) {
        throw new functions.https.HttpsError("invalid-argument", "uid est requis.");
    }
    if (targetUid === callerUid) {
        throw new functions.https.HttpsError("failed-precondition", "Impossible de supprimer votre propre compte administrateur actif.");
    }

    if (!email) {
        const targetDoc = await admin.firestore().collection("users").doc(targetUid).get();
        if (targetDoc.exists && typeof targetDoc.data()?.email === "string") {
            email = targetDoc.data().email.trim();
        }
    }

    let authDeleted = false;
    let authStatus = "deleted";
    let resolvedAuthUid = null;

    try {
        await admin.auth().deleteUser(targetUid);
        authDeleted = true;
        authStatus = "deleted";
    } catch (err) {
        if (err?.code === "auth/user-not-found") {
            if (email) {
                try {
                    const userRecord = await admin.auth().getUserByEmail(email);
                    if (userRecord.uid === callerUid) {
                        throw new functions.https.HttpsError("failed-precondition", "Impossible de supprimer votre propre compte administrateur actif.");
                    }
                    await admin.auth().deleteUser(userRecord.uid);
                    authDeleted = true;
                    authStatus = "deleted_by_email";
                    resolvedAuthUid = userRecord.uid;
                } catch (lookupErr) {
                    if (lookupErr instanceof functions.https.HttpsError) throw lookupErr;
                    if (lookupErr?.code === "auth/user-not-found") {
                        authDeleted = false;
                        authStatus = "already_missing";
                    } else {
                        throw new functions.https.HttpsError("internal", lookupErr.message || "Erreur suppression Firebase Auth.");
                    }
                }
            } else {
                authDeleted = false;
                authStatus = "already_missing";
            }
        } else {
            throw new functions.https.HttpsError("internal", err.message || "Erreur suppression Firebase Auth.");
        }
    }

    await admin.firestore().collection("users").doc(targetUid).delete();
    if (resolvedAuthUid && resolvedAuthUid !== targetUid) {
        await admin.firestore().collection("users").doc(resolvedAuthUid).delete();
    }

    return {
        success: true,
        uid: targetUid,
        authDeleted,
        authStatus,
        firestoreDeleted: true,
    };
});
